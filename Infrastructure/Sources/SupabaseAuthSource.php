<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Sources;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use Plugins\Import\Application\Credentials\ForeignPasswordMapper;
use Plugins\Import\Application\Ports\AccountSource;
use Plugins\Import\Application\Ports\SupabaseReader;
use Plugins\Import\Domain\ImportedAccount;

/**
 * Supabase Auth users, from `auth.users`, with `encrypted_password` (bcrypt)
 * carried as it is.
 *
 * A soft-deleted user (`deleted_at` set) is imported as DISABLED rather than
 * dropped: whether a deleted account should exist is the destination's decision,
 * and an importer that quietly omits rows is the thing this plugin is about not
 * being. A ban (`banned_until` in the future) also becomes `disabled`.
 *
 * An empty or null `encrypted_password` — every OAuth-only user — means "no
 * password", and is reported as such; it is not an unrecognised hash.
 */
final class SupabaseAuthSource implements AccountSource
{
    public function __construct(
        private readonly SupabaseReader $reader,
        private readonly ClockPort $clock,
        private readonly ForeignPasswordMapper $mapper = new ForeignPasswordMapper(),
        private readonly int $pageSize = 500,
    ) {}

    public function accounts(): iterable
    {
        foreach (KeysetRows::of($this->reader, 'auth', 'users', 'id', $this->pageSize) as $row) {
            yield $this->account($row);
        }
    }

    public function label(): string
    {
        return 'supabase:' . $this->reader->identity();
    }

    public function describe(): string
    {
        return 'supabase auth.users via ' . $this->reader->describe();
    }

    /** @param array<string,mixed> $row */
    private function account(array $row): ImportedAccount
    {
        $stored   = (string) ($row['encrypted_password'] ?? '');
        $meta     = $this->meta($row['raw_user_meta_data'] ?? null);
        $banned   = $this->future($row['banned_until'] ?? null);
        $deleted  = ($row['deleted_at'] ?? null) !== null;

        return new ImportedAccount(
            sourceId:      (string) $row['id'],
            email:         isset($row['email']) && $row['email'] !== '' ? (string) $row['email'] : null,
            displayName:   isset($meta['full_name']) ? (string) $meta['full_name'] : (isset($meta['name']) ? (string) $meta['name'] : null),
            phone:         isset($row['phone']) && $row['phone'] !== '' ? (string) $row['phone'] : null,
            emailVerified: ($row['email_confirmed_at'] ?? null) !== null,
            disabled:      $banned || $deleted,
            password:      $stored === '' ? null : $this->mapper->fromStored($stored),
            createdAt:     isset($row['created_at']) ? (string) $row['created_at'] : null,
        );
    }

    /** @return array<string,mixed> */
    private function meta(mixed $raw): array
    {
        if (\is_array($raw)) {
            return $raw;
        }

        $decoded = \is_string($raw) ? json_decode($raw, true) : null;

        return \is_array($decoded) ? $decoded : [];
    }

    private function future(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        try {
            return (new \DateTimeImmutable((string) $value))->getTimestamp() > $this->clock->timestamp();
        } catch (\Exception) {
            // An unreadable ban timestamp is treated as a ban: the safe error
            // for an account whose state is unknown is to leave it locked.
            return true;
        }
    }
}
