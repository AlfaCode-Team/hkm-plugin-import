<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Gateways;

use Plugins\Import\Application\Ports\AccessTokenProvider;

/**
 * A bearer token supplied from outside — `gcloud auth print-access-token`
 * into IMPORT_FIRESTORE_ACCESS_TOKEN, or the emulator's fixed `owner`.
 *
 * It expires in an hour and this class cannot refresh it. That is the right
 * trade for a one-off migration: no private key has to be on the machine.
 */
final class StaticAccessToken implements AccessTokenProvider
{
    public function __construct(#[\SensitiveParameter] private readonly string $token)
    {
        if ($token === '') {
            throw new \InvalidArgumentException('An access token cannot be empty.');
        }
    }

    public function token(): string
    {
        return $this->token;
    }

    public function forget(): void
    {
        // Nothing to refresh from. The next call fails with the server's 401.
    }

    public function __debugInfo(): array
    {
        return ['token' => '[redacted]'];
    }
}
