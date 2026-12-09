<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientPort;
use Plugins\Import\Application\Ports\AccessTokenProvider;
use Plugins\Import\Application\Ports\FirestoreReader;
use Plugins\Import\Infrastructure\Config\ImportConfig;
use Plugins\Import\Infrastructure\Gateways\FirestoreRestClient;
use Plugins\Import\Infrastructure\Gateways\ServiceAccountAccessToken;
use Plugins\Import\Infrastructure\Gateways\StaticAccessToken;

/**
 * One place that turns configuration into a Firestore reader.
 *
 * It exists because there are now TWO callers — the import run and the
 * read-only inspection surface — and a credential is the last thing that
 * should be decided in two places. When a second copy of this drifts, the
 * symptom is an import that authenticates and an inspection that does not (or
 * worse, the reverse), against the same project, with no error that says so.
 *
 * Nothing here logs, prints or returns a credential: the only value that
 * leaves is a reader, and {@see FirestoreRestClient::describe()} names the
 * project and the database and no key material.
 */
final readonly class FirestoreFactory
{
    /**
     * The access token provider the configuration asks for, in precedence
     * order: emulator, explicit token, service account.
     *
     * @throws \RuntimeException when none of the three is configured
     */
    public static function token(ImportConfig $config, HttpClientPort $http, ClockPort $clock): AccessTokenProvider
    {
        if ($config->firestoreEmulator !== '') {
            // The emulator accepts the fixed bearer `owner` and verifies nothing.
            return new StaticAccessToken('owner');
        }

        if ($config->firestoreAccessToken !== '') {
            return new StaticAccessToken($config->firestoreAccessToken);
        }

        if ($config->firestoreCredentials !== '') {
            return ServiceAccountAccessToken::from($config->firestoreCredentials, $http, $clock);
        }

        throw new \RuntimeException(
            'No Google credential is configured. Set IMPORT_FIRESTORE_CREDENTIALS (service-account JSON or a path to it), '
            . 'or IMPORT_FIRESTORE_ACCESS_TOKEN (e.g. from `gcloud auth print-access-token`), or IMPORT_FIRESTORE_EMULATOR_HOST.',
        );
    }

    /**
     * A reader for the configured project.
     *
     * @param int $pageSize clamped to the 1..300 the REST API accepts; a caller
     *                      asking for more would otherwise get a 400 from
     *                      Google rather than a message naming the limit.
     */
    public static function reader(
        ImportConfig $config,
        HttpClientPort $http,
        ClockPort $clock,
        int $pageSize = 100,
    ): FirestoreReader {
        return new FirestoreRestClient(
            http:         $http,
            token:        self::token($config, $http, $clock),
            projectId:    $config->firestoreProject,
            database:     $config->firestoreDatabase,
            pageSize:     max(1, min(300, $pageSize)),
            timeout:      $config->timeout,
            emulatorHost: $config->firestoreEmulator,
        );
    }

    /** Whether a reader could be built at all, without building one. */
    public static function configured(ImportConfig $config): bool
    {
        return $config->firestoreProject !== ''
            && ($config->firestoreEmulator !== ''
                || $config->firestoreAccessToken !== ''
                || $config->firestoreCredentials !== '');
    }
}
