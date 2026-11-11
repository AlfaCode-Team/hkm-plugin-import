<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Gateways;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientPort;
use Plugins\Import\Application\Ports\AccessTokenProvider;
use Plugins\Import\Application\Ports\FirebaseAuthReader;

/**
 * Identity Toolkit: the project's hash configuration, and `downloadAccount`.
 *
 * Not exercised against real Firebase — see {@see FirestoreRestClient}.
 */
final class FirebaseAuthRestClient extends GoogleRestClient implements FirebaseAuthReader
{
    /** `maxResults` for downloadAccount is documented as at most 1000. */
    public const MAX_PAGE = 1000;

    public function __construct(
        HttpClientPort $http,
        AccessTokenProvider $token,
        private readonly string $projectId,
        private readonly int $pageSize = 500,
        int $timeout = 30,
        private readonly string $baseUrl = 'https://identitytoolkit.googleapis.com',
    ) {
        parent::__construct($http, $token, $timeout);

        if ($projectId === '') {
            throw new \InvalidArgumentException('A Firebase project id is required (IMPORT_FIRESTORE_PROJECT_ID).');
        }

        if ($pageSize < 1 || $pageSize > self::MAX_PAGE) {
            throw new \InvalidArgumentException('The Firebase Auth page size must be between 1 and ' . self::MAX_PAGE . '.');
        }
    }

    public function hashConfig(): array
    {
        $config = $this->call(
            'GET',
            $this->baseUrl . '/admin/v2/projects/' . rawurlencode($this->projectId) . '/config',
            layer: 'gateway.import.firebase.config',
        );

        $hash = $config['signIn']['hashConfig'] ?? [];

        return \is_array($hash) ? $hash : [];
    }

    public function downloadAccounts(?string $pageToken): array
    {
        $body = ['targetProjectId' => $this->projectId, 'maxResults' => $this->pageSize];

        if ($pageToken !== null) {
            $body['nextPageToken'] = $pageToken;
        }

        $response = $this->call(
            'POST',
            $this->baseUrl . '/identitytoolkit/v3/relyingparty/downloadAccount',
            json:  $body,
            layer: 'gateway.import.firebase.download_account',
        );

        $next = $response['nextPageToken'] ?? null;

        return [
            'users'         => array_values(array_filter((array) ($response['users'] ?? []), '\is_array')),
            'nextPageToken' => \is_string($next) && $next !== '' ? $next : null,
        ];
    }

    public function project(): string
    {
        return $this->projectId;
    }

    public function describe(): string
    {
        return 'firebase-auth project=' . $this->projectId;
    }
}
