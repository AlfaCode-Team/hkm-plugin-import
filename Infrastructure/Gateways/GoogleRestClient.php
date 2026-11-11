<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Gateways;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientPort;
use Plugins\Import\Application\Ports\AccessTokenProvider;

/**
 * One authenticated JSON call to a Google API, with every failure turned into a
 * GatewayException. Outbound HTTP goes through HttpClientPort and nothing else.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * What an error message may contain
 * ────────────────────────────────────────────────────────────────────────────
 * The status code, Google's own `error.status` and the first 300 characters of
 * `error.message`. Not the request, not the headers, not the token. A 403 on
 * `listCollectionIds` is the commonest real failure and its message names the
 * missing IAM permission, which is exactly what the operator needs.
 */
abstract class GoogleRestClient
{
    /** A page of a million small documents is fine; a runaway body is not. */
    private const MAX_RESPONSE_BYTES = 67_108_864;

    public function __construct(
        protected readonly HttpClientPort $http,
        protected readonly AccessTokenProvider $token,
        protected readonly int $timeout = 30,
    ) {}

    /**
     * @param array<string,scalar>|null $query
     * @param array<string,mixed>|null  $json
     * @return array<string,mixed>
     */
    protected function call(string $method, string $url, ?array $query = null, ?array $json = null, string $layer = 'gateway.import.google'): array
    {
        for ($attempt = 0; ; $attempt++) {
            $options = [
                'headers'            => ['Authorization' => 'Bearer ' . $this->token->token(), 'Accept' => 'application/json'],
                'timeout'            => $this->timeout,
                'max_response_bytes' => self::MAX_RESPONSE_BYTES,
                // Every call here is a READ, including the POSTs, so a transient
                // 5xx/429 is safe to repeat. The default retries GET only.
                'retry_methods'      => ['GET', 'POST'],
            ];

            if ($query !== null && $query !== []) {
                $options['query'] = $query;
            }

            if ($json !== null) {
                $options['json'] = $json;
            }

            $response = $this->http->request($method, $url, $options);

            if ($response->status() === 401 && $attempt === 0) {
                // An expired token: mint a fresh one once, then give up. Looping
                // would hammer the API with a credential it keeps refusing.
                $this->token->forget();

                continue;
            }

            if (!$response->ok()) {
                throw $this->failure($response->status(), $response->json(), $layer);
            }

            $decoded = $response->json();

            if (!\is_array($decoded)) {
                // An empty 200 body is valid for a listing with no results.
                if (trim($response->body()) === '' || trim($response->body()) === '{}') {
                    return [];
                }

                throw new GatewayException(
                    'Google returned a response that is not JSON.',
                    layer:   $layer,
                    context: ['status' => $response->status()],
                );
            }

            return $decoded;
        }
    }

    private function failure(int $status, mixed $body, string $layer): GatewayException
    {
        $error   = \is_array($body) && \is_array($body['error'] ?? null) ? $body['error'] : [];
        $message = substr((string) ($error['message'] ?? ''), 0, 300);
        $code    = (string) ($error['status'] ?? '');

        return new GatewayException(
            \sprintf(
                'Google API call failed with HTTP %d%s%s',
                $status,
                $code !== '' ? " ({$code})" : '',
                $message !== '' ? ': ' . $message : '.',
            ),
            layer:   $layer,
            context: ['status' => $status, 'google_status' => $code],
        );
    }
}
