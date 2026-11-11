<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Gateways;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientPort;
use Plugins\Import\Application\Ports\AccessTokenProvider;
use Plugins\Import\Application\Ports\FirestoreReader;

/**
 * Firestore REST v1: the two listing calls a complete traversal needs.
 *
 * NOT exercised against a real Firestore by this plugin's tests — they drive
 * it through a fake HttpClientPort and check the request SHAPE (URL, verb,
 * `showMissing`, token parameter). Whether Firestore answers those requests
 * exactly as the documentation says is unverified here.
 */
final class FirestoreRestClient extends GoogleRestClient implements FirestoreReader
{
    public function __construct(
        HttpClientPort $http,
        AccessTokenProvider $token,
        private readonly string $projectId,
        private readonly string $database = '(default)',
        private readonly int $pageSize = 100,
        int $timeout = 30,
        private readonly string $emulatorHost = '',
    ) {
        parent::__construct($http, $token, $timeout);

        if ($projectId === '') {
            throw new \InvalidArgumentException('A Firestore project id is required (IMPORT_FIRESTORE_PROJECT_ID).');
        }

        if ($pageSize < 1 || $pageSize > 300) {
            // 300 is documented as the ceiling for documents.list pageSize;
            // asking for more is silently clamped by the server, which would
            // make the CONFIGURED size a lie in the logs.
            throw new \InvalidArgumentException('The Firestore page size must be between 1 and 300.');
        }
    }

    public function listCollectionIds(string $parentDocument, ?string $pageToken): array
    {
        $body = ['pageSize' => $this->pageSize];

        if ($pageToken !== null) {
            $body['pageToken'] = $pageToken;
        }

        $url = $this->root() . ($parentDocument === '' ? '' : '/' . self::path($parentDocument)) . ':listCollectionIds';

        $response = $this->call('POST', $url, json: $body, layer: 'gateway.import.firestore.list_collections');

        return [
            'ids'           => array_values(array_map('strval', (array) ($response['collectionIds'] ?? []))),
            'nextPageToken' => $this->nextToken($response),
        ];
    }

    public function listDocuments(string $collection, ?string $pageToken): array
    {
        $query = ['pageSize' => $this->pageSize, 'showMissing' => 'true'];

        if ($pageToken !== null) {
            $query['pageToken'] = $pageToken;
        }

        $response = $this->call(
            'GET',
            $this->root() . '/' . self::path($collection),
            query: $query,
            layer: 'gateway.import.firestore.list_documents',
        );

        return [
            'documents'     => array_values(array_filter((array) ($response['documents'] ?? []), '\is_array')),
            'nextPageToken' => $this->nextToken($response),
        ];
    }

    public function documentsPrefix(): string
    {
        return 'projects/' . $this->projectId . '/databases/' . $this->database . '/documents/';
    }

    public function describe(): string
    {
        return \sprintf(
            'firestore project=%s database=%s%s',
            $this->projectId,
            $this->database,
            $this->emulatorHost !== '' ? ' (emulator)' : '',
        );
    }

    private function root(): string
    {
        $base = $this->emulatorHost !== ''
            ? 'http://' . $this->emulatorHost
            : 'https://firestore.googleapis.com';

        $db = $this->database === '(default)' ? '(default)' : rawurlencode($this->database);

        return $base . '/v1/projects/' . rawurlencode($this->projectId) . '/databases/' . $db . '/documents';
    }

    /** Each segment encoded; the `/` between them kept. */
    private static function path(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /** @param array<string,mixed> $response */
    private function nextToken(array $response): ?string
    {
        $t = $response['nextPageToken'] ?? null;

        return \is_string($t) && $t !== '' ? $t : null;
    }
}
