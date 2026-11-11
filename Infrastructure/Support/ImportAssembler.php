<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Support;

use Plugins\Import\Application\Ports\AccountDestination;
use Plugins\Import\Application\Ports\AccountSource;
use Plugins\Import\Application\Ports\ImportDestination;
use Plugins\Import\Application\Ports\ImportSource;
use Plugins\Import\Domain\TableSchema;
use Plugins\Import\Infrastructure\Config\SchemaFile;
use Plugins\Import\Infrastructure\Gateways\FirebaseAuthRestClient;
use Plugins\Import\Infrastructure\Gateways\FirestoreRestClient;
use Plugins\Import\Infrastructure\Gateways\PdoSupabaseReader;
use Plugins\Import\Infrastructure\Gateways\ServiceAccountAccessToken;
use Plugins\Import\Infrastructure\Gateways\StaticAccessToken;
use Plugins\Import\Infrastructure\Persistence\DocumentStoreAccountDestination;
use Plugins\Import\Infrastructure\Persistence\DocumentStoreDestination;
use Plugins\Import\Infrastructure\Persistence\SqlAccountDestination;
use Plugins\Import\Infrastructure\Persistence\SqlDestination;
use Plugins\Import\Infrastructure\Sources\CsvSource;
use Plugins\Import\Infrastructure\Sources\FirebaseAuthSource;
use Plugins\Import\Infrastructure\Sources\FirestoreSource;
use Plugins\Import\Infrastructure\Sources\FirestoreValueDecoder;
use Plugins\Import\Infrastructure\Sources\JsonSource;
use Plugins\Import\Infrastructure\Sources\SupabaseAuthSource;
use Plugins\Import\Infrastructure\Sources\SupabaseSource;

/**
 * Builds sources and destinations from command-line options.
 *
 * Kept out of the command so the wiring — which option picks which class, what
 * is refused when an option is missing — is testable without a terminal.
 *
 * CREDENTIALS COME FROM THE ENVIRONMENT ONLY ({@see ImportEnvironment::$config}).
 * There is no option that carries one.
 */
final class ImportAssembler
{
    public const RECORD_SOURCES  = ['firestore', 'supabase', 'csv', 'json'];
    public const ACCOUNT_SOURCES = ['firebase-auth', 'supabase-auth'];

    public function __construct(private readonly ImportEnvironment $env) {}

    public static function isAccountSource(string $source): bool
    {
        return \in_array($source, self::ACCOUNT_SOURCES, true);
    }

    /** @param array<string,mixed> $o */
    public function records(string $source, array $o): ImportSource
    {
        $config = $this->env->config;

        return match ($source) {
            'firestore' => new FirestoreSource(
                reader:          new FirestoreRestClient(
                    http:         $this->env->http(),
                    token:        $this->token(),
                    projectId:    $config->firestoreProject,
                    database:     $config->firestoreDatabase,
                    pageSize:     min(300, (int) ($o['page-size'] ?? $config->batchSize)),
                    timeout:      $config->timeout,
                    emulatorHost: $config->firestoreEmulator,
                ),
                decoder:         new FirestoreValueDecoder(($o['bytes'] ?? 'refuse') === 'base64'),
                onlyCollections: self::csvList($o['collections'] ?? ''),
                maxPages:        $config->maxPages,
            ),

            'supabase' => new SupabaseSource(
                reader:   $this->supabase(),
                tables:   self::csvList($o['tables'] ?? ''),
                schema:   $config->supabaseSchema,
                pageSize: (int) ($o['page-size'] ?? $config->batchSize),
            ),

            'csv' => new CsvSource(
                path:       self::file($o),
                collection: self::collection($o),
                idColumn:   self::str($o['id-column'] ?? null),
                schema:     $this->singleSchema($o),
                untyped:    (bool) ($o['untyped'] ?? false),
                lineIds:    (bool) ($o['line-ids'] ?? false),
                delimiter:  (string) ($o['delimiter'] ?? ','),
            ),

            'json' => new JsonSource(
                path:       self::file($o),
                collection: self::collection($o),
                idField:    (string) ($o['id-field'] ?? 'id'),
                ndjson:     ($o['format'] ?? 'array') === 'ndjson',
                schema:     $this->singleSchema($o),
                maxBytes:   $config->jsonMaxBytes,
            ),

            default => throw new \InvalidArgumentException('Not a record source: ' . $source),
        };
    }

    /** @param array<string,mixed> $o */
    public function accounts(string $source, array $o): AccountSource
    {
        $config = $this->env->config;

        return match ($source) {
            'firebase-auth' => new FirebaseAuthSource(
                reader:   new FirebaseAuthRestClient(
                    http:      $this->env->http(),
                    token:     $this->token(),
                    projectId: $config->firestoreProject,
                    pageSize:  min(FirebaseAuthRestClient::MAX_PAGE, (int) ($o['page-size'] ?? 500)),
                    timeout:   $config->timeout,
                    baseUrl:   $config->firebaseAuthBaseUrl,
                ),
                maxPages: $config->maxPages,
            ),

            'supabase-auth' => new SupabaseAuthSource(
                reader:   $this->supabase(),
                clock:    $this->env->clock(),
                pageSize: (int) ($o['page-size'] ?? 500),
            ),

            default => throw new \InvalidArgumentException('Not an account source: ' . $source),
        };
    }

    /** @param array<string,mixed> $o */
    public function destination(string $to, array $o): ImportDestination
    {
        return match ($to) {
            'documents' => new DocumentStoreDestination($this->env->documentStore()),
            'sql'       => new SqlDestination($this->env->database(), $this->schemas($o)),
            default     => throw new \InvalidArgumentException('Unknown destination: ' . $to),
        };
    }

    /** @param array<string,mixed> $o */
    public function accountDestination(string $to, array $o): AccountDestination
    {
        return match ($to) {
            'documents' => new DocumentStoreAccountDestination($this->env->documentStore()),
            'sql'       => new SqlAccountDestination($this->env->database(), $this->env->clock()),
            default     => throw new \InvalidArgumentException('Unknown destination: ' . $to),
        };
    }

    // ── helpers ────────────────────────────────────────────────────────────

    private function token(): \Plugins\Import\Application\Ports\AccessTokenProvider
    {
        $c = $this->env->config;

        if ($c->firestoreEmulator !== '') {
            // The emulator accepts the fixed bearer `owner` and verifies nothing.
            return new StaticAccessToken('owner');
        }

        if ($c->firestoreAccessToken !== '') {
            return new StaticAccessToken($c->firestoreAccessToken);
        }

        if ($c->firestoreCredentials !== '') {
            return ServiceAccountAccessToken::from($c->firestoreCredentials, $this->env->http(), $this->env->clock());
        }

        throw new \RuntimeException(
            'No Google credential is configured. Set IMPORT_FIRESTORE_CREDENTIALS (service-account JSON or a path to it), '
            . 'or IMPORT_FIRESTORE_ACCESS_TOKEN (e.g. from `gcloud auth print-access-token`), or IMPORT_FIRESTORE_EMULATOR_HOST.',
        );
    }

    private function supabase(): PdoSupabaseReader
    {
        $c = $this->env->config;

        if ($c->supabaseDsn === '') {
            throw new \RuntimeException('IMPORT_SUPABASE_DSN is not set (e.g. "pgsql:host=db.xxx.supabase.co;port=5432;dbname=postgres").');
        }

        return PdoSupabaseReader::connect($c->supabaseDsn, $c->supabaseUser, $c->supabasePassword);
    }

    /**
     * @param array<string,mixed> $o
     * @return array<string,TableSchema>
     */
    private function schemas(array $o): array
    {
        $path = self::str($o['schema'] ?? null);

        if ($path === null) {
            throw new \InvalidArgumentException('Writing to SQL needs --schema=<file>.');
        }

        return SchemaFile::load($path);
    }

    /** @param array<string,mixed> $o */
    private function singleSchema(array $o): ?TableSchema
    {
        $path = self::str($o['schema'] ?? null);

        if ($path === null) {
            return null;
        }

        $all  = SchemaFile::load($path);
        $name = self::collection($o);

        if (!isset($all[$name])) {
            throw new \InvalidArgumentException(\sprintf('The schema file does not declare the table "%s".', $name));
        }

        return $all[$name];
    }

    /** @param array<string,mixed> $o */
    private static function file(array $o): string
    {
        return self::str($o['file'] ?? null) ?? throw new \InvalidArgumentException('This source needs --file=<path>.');
    }

    /** @param array<string,mixed> $o */
    private static function collection(array $o): string
    {
        return self::str($o['collection'] ?? null) ?? throw new \InvalidArgumentException('This source needs --collection=<name>.');
    }

    private static function str(mixed $v): ?string
    {
        return \is_string($v) && $v !== '' ? $v : null;
    }

    /** @return list<string> */
    public static function csvList(mixed $v): array
    {
        return \is_string($v) && $v !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $v)), static fn (string $s): bool => $s !== ''))
            : [];
    }
}
