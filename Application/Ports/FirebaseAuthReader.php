<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Ports;

interface FirebaseAuthReader
{
    /**
     * The project's password-hash configuration (`signIn.hashConfig`).
     *
     * @return array<string,mixed>
     */
    public function hashConfig(): array;

    /**
     * One page of `downloadAccount`.
     *
     * @return array{users: list<array<string,mixed>>, nextPageToken: ?string}
     */
    public function downloadAccounts(?string $pageToken): array;

    /** Credential-free label, e.g. the project id. */
    public function project(): string;

    public function describe(): string;
}
