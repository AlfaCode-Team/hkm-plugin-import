<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use Plugins\Import\API\Contracts\FirestoreInspectionContract;
use Plugins\Import\Application\Ports\DocumentDecoder;
use Plugins\Import\Application\Ports\FirestoreReader;

/**
 * Reads a Firestore database and reports what is in it. Writes nothing.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * IT TAKES SCALARS AND A FACTORY, NOT ImportConfig
 * ────────────────────────────────────────────────────────────────────────────
 * `ImportConfig` lives in Infrastructure because it knows environment variable
 * names, and this layer may not import Infrastructure (the plugin's own
 * ManifestTest enforces it). So the Provider — which is allowed to know both —
 * unpacks the configuration into the four facts this service actually uses,
 * and hands over a closure that builds the reader.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * THE READER IS BUILT LAZILY
 * ────────────────────────────────────────────────────────────────────────────
 *  - {@see configured()} must answer on a deployment with NO credential, and
 *    building a service-account token provider there would throw while
 *    answering the question "is one configured?".
 *  - A service-account credential is exchanged for an access token over the
 *    network. Building it eagerly would make every request that merely
 *    resolves this binding pay a round trip to Google, including the many that
 *    never call a method on it.
 */
final class FirestoreInspectionService implements FirestoreInspectionContract
{
    private ?FirestoreReader $reader = null;

    /**
     * @param \Closure(): FirestoreReader $makeReader built on first use, never in the constructor
     */
    public function __construct(
        private readonly Identity $identity,
        private readonly DocumentDecoder $decoder,
        private readonly \Closure $makeReader,
        private readonly string $projectId,
        private readonly string $database,
        private readonly bool $credentialPresent,
        private readonly bool $emulator = false,
        ?FirestoreReader $reader = null,
    ) {
        $this->reader = $reader;
    }

    public function configured(): bool
    {
        return $this->projectId !== '' && $this->credentialPresent;
    }

    public function describe(): string
    {
        if (!$this->configured()) {
            return 'firestore: not configured';
        }

        return \sprintf(
            'firestore: project=%s database=%s%s',
            $this->projectId,
            $this->database,
            $this->emulator ? ' (emulator)' : '',
        );
    }

    /** @return list<string> */
    public function collections(string $parentDocument = ''): array
    {
        $this->authorize();

        $reader = $this->reader();
        $ids    = [];
        $token  = null;

        do {
            $page  = $reader->listCollectionIds($parentDocument, $token);
            $ids   = [...$ids, ...$page['ids']];
            $token = $page['nextPageToken'];
        } while ($token !== null && \count($ids) < 1000);

        return $ids;
    }

    /**
     * @return array{documents: list<array{id:string, path:string, exists:bool, fields:array<string,mixed>, problem:?string}>, nextPageToken: ?string}
     */
    public function documents(string $collection, ?string $pageToken = null): array
    {
        $this->authorize();

        $reader = $this->reader();
        $prefix = $reader->documentsPrefix();
        $page   = $reader->listDocuments($collection, $pageToken);
        $out    = [];

        foreach ($page['documents'] as $document) {
            $name = (string) ($document['name'] ?? '');
            $path = str_starts_with($name, $prefix) ? substr($name, \strlen($prefix)) : $name;

            // Exactly the test FirestoreSource applies, and for the same reason:
            // a path that is only a PARENT of other documents carries neither
            // timestamp. An absent `fields` proves nothing — an empty map is
            // absent too.
            $exists  = isset($document['createTime']) || isset($document['updateTime']);
            $fields  = [];
            $problem = null;

            try {
                $fields = $this->decoder->fields(\is_array($document['fields'] ?? null) ? $document['fields'] : []);
            } catch (\DomainException $e) {
                // Reported, never dropped. A document this build cannot decode
                // is precisely the one an operator has to see before deciding.
                $problem = $e->getMessage();
            }

            $cut = strrpos($path, '/');

            $out[] = [
                'id'      => $cut === false ? $path : substr($path, $cut + 1),
                'path'    => $path,
                'exists'  => $exists,
                'fields'  => $fields,
                'problem' => $problem,
            ];
        }

        return ['documents' => $out, 'nextPageToken' => $page['nextPageToken']];
    }

    /** @return array{count:int, truncated:bool} */
    public function countDocuments(string $collection, int $ceiling = 10_000): array
    {
        $this->authorize();

        if ($ceiling < 1) {
            throw new ServiceException(
                'import.inspect.ceiling_invalid',
                layer:   'service.import.inspect',
                context: ['ceiling' => $ceiling],
            );
        }

        $reader = $this->reader();
        $count  = 0;
        $token  = null;

        do {
            $page   = $reader->listDocuments($collection, $token);
            $count += \count($page['documents']);
            $token  = $page['nextPageToken'];

            if ($count >= $ceiling) {
                // `truncated` is the difference between "this is the total" and
                // "there are at least this many". A caller that cannot tell the
                // two apart will print a floor as a total.
                return ['count' => $count, 'truncated' => $token !== null];
            }
        } while ($token !== null);

        return ['count' => $count, 'truncated' => false];
    }

    // ── internals ──────────────────────────────────────────────────────────

    private function reader(): FirestoreReader
    {
        if ($this->reader !== null) {
            return $this->reader;
        }

        if (!$this->configured()) {
            throw new ServiceException(
                'import.inspect.not_configured',
                layer:   'service.import.inspect',
                context: ['need' => 'IMPORT_FIRESTORE_PROJECT_ID and one of IMPORT_FIRESTORE_CREDENTIALS / IMPORT_FIRESTORE_ACCESS_TOKEN / IMPORT_FIRESTORE_EMULATOR_HOST'],
            );
        }

        try {
            return $this->reader = ($this->makeReader)();
        } catch (\RuntimeException $e) {
            // A missing HTTP client or an unreadable credential file. Named,
            // not swallowed — and never echoed with the credential in it.
            throw new ServiceException(
                'import.inspect.unavailable',
                layer:    'service.import.inspect',
                context:  ['reason' => $e->getMessage()],
                previous: $e,
            );
        }
    }

    /**
     * The same permission {@see ImportService} requires.
     *
     * Reading a foreign production database with the application's own
     * credential is the same privilege as copying it, even though only one of
     * the two leaves a mark behind.
     */
    private function authorize(): void
    {
        if (!$this->identity->hasPermission('data:import')) {
            throw new ServiceException(
                'import.unauthorized',
                layer:   'service.import.inspect',
                context: ['userId' => $this->identity->userId],
            );
        }
    }
}
