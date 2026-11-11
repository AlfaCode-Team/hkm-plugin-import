<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Gateways;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientPort;
use Plugins\Import\Application\Ports\AccessTokenProvider;

/**
 * Google service-account JWT → OAuth2 access token.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * WHY THIS IS NOT hkm-plugin-firestore's AccessToken
 * ════════════════════════════════════════════════════════════════════════════
 *
 * That plugin mints exactly this token, and it is the right thing to reuse —
 * but its `AccessToken`, `ServiceAccount` and `Jwt` are Infrastructure classes,
 * not part of what it exposes (it exposes DocumentStorePort and nothing else),
 * and the access rules forbid importing another module's internals. What the
 * published port CANNOT do is the actual job here: list the subcollections of a
 * document, and see a document that exists only as a parent path. So the
 * writing side reuses that plugin through DocumentStorePort (any store works),
 * and this READ side carries the ~60 lines of RS256 that a second consumer of
 * the same Google API needs.
 *
 * The private key never leaves this object: it is not in `__debugInfo`, any
 * exception message, or any log line.
 */
final class ServiceAccountAccessToken implements AccessTokenProvider
{
    public const SCOPE = 'https://www.googleapis.com/auth/cloud-platform';

    private ?string $cached  = null;
    private int $expiresAt   = 0;

    private function __construct(
        private readonly string $clientEmail,
        #[\SensitiveParameter] private readonly string $privateKey,
        private readonly string $tokenUri,
        private readonly HttpClientPort $http,
        private readonly ClockPort $clock,
    ) {}

    /**
     * @param string $credentials the service-account JSON itself, or a path to the file
     */
    public static function from(
        #[\SensitiveParameter] string $credentials,
        HttpClientPort $http,
        ClockPort $clock,
    ): self {
        $json = trim($credentials);

        if ($json !== '' && $json[0] !== '{' && is_file($json)) {
            $json = (string) file_get_contents($json);
        }

        $data = json_decode($json, true);

        if (!\is_array($data)) {
            throw new \InvalidArgumentException(
                'IMPORT_FIRESTORE_CREDENTIALS is neither service-account JSON nor the path of a readable file containing it.',
            );
        }

        $email = (string) ($data['client_email'] ?? '');
        $key   = (string) ($data['private_key'] ?? '');
        $uri   = (string) ($data['token_uri'] ?? 'https://oauth2.googleapis.com/token');

        if ($email === '' || $key === '') {
            throw new \InvalidArgumentException('The service-account credentials lack client_email or private_key.');
        }

        // The key will be used to sign an assertion and send it to this URL. A
        // credential file is trusted, but it is also a place people paste things
        // into, and "send my signed assertion over http://" is not a mistake to
        // let through.
        if (!str_starts_with($uri, 'https://')) {
            throw new \InvalidArgumentException('The service account\'s token_uri must be https.');
        }

        return new self($email, $key, $uri, $http, $clock);
    }

    public function token(): string
    {
        // Refreshed a minute early so a long page fetch does not carry a token
        // that expires mid-request.
        if ($this->cached !== null && $this->clock->timestamp() < $this->expiresAt - 60) {
            return $this->cached;
        }

        $now       = $this->clock->timestamp();
        $assertion = $this->assertion($now);

        $response = $this->http->request('POST', $this->tokenUri, [
            'form'    => ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $assertion],
            'timeout' => 15,
        ]);

        $body = $response->json();

        if (!$response->ok() || !\is_array($body) || !isset($body['access_token'])) {
            // The response body is NOT included: an error from the token
            // endpoint can echo parts of the assertion.
            throw new GatewayException(
                'Google refused the service-account token exchange (HTTP ' . $response->status() . '). '
                . 'Check that the key is current and the account may use the API.',
                layer: 'gateway.import.google_token',
                context: ['status' => $response->status()],
            );
        }

        $this->cached    = (string) $body['access_token'];
        $this->expiresAt = $now + (int) ($body['expires_in'] ?? 3600);

        return $this->cached;
    }

    public function forget(): void
    {
        $this->cached    = null;
        $this->expiresAt = 0;
    }

    /** The signed JWT. Public so a test can verify the signature with the public key. */
    public function assertion(int $now): string
    {
        $header = self::b64u((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = self::b64u((string) json_encode([
            'iss'   => $this->clientEmail,
            'scope' => self::SCOPE,
            'aud'   => $this->tokenUri,
            'iat'   => $now,
            'exp'   => $now + 3600,
        ]));

        $signing   = $header . '.' . $claims;
        $signature = '';
        $key       = openssl_pkey_get_private($this->privateKey);

        if ($key === false || !openssl_sign($signing, $signature, $key, \OPENSSL_ALGO_SHA256)) {
            // Deliberately without openssl_error_string(): it can quote the key.
            throw new \InvalidArgumentException('The service account private key could not be used to sign.');
        }

        return $signing . '.' . self::b64u($signature);
    }

    private static function b64u(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public function __debugInfo(): array
    {
        return ['clientEmail' => $this->clientEmail, 'privateKey' => '[redacted]'];
    }
}
