<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\Import\Application\Ports\AccountDestination;
use Plugins\Import\Application\Ports\WriteOutcome;
use Plugins\Import\Application\Ports\WriteResult;
use Plugins\Import\Domain\ImportedAccount;
use Plugins\Import\Domain\OnExisting;

/**
 * Lands accounts in `import_accounts` (see the migration) on ONE DatabasePort
 * instance, one transaction per batch. Keyed by (source, source_id).
 */
final class SqlAccountDestination implements AccountDestination
{
    public const TABLE = 'import_accounts';

    public function __construct(
        private readonly DatabasePort $db,
        private readonly ClockPort $clock,
    ) {}

    public function write(array $batch, string $source, OnExisting $onExisting): array
    {
        $own = !$this->db->inTransaction();

        try {
            if ($own) {
                $this->db->beginTransaction();
            }

            $results = [];

            foreach ($batch as $account) {
                $results[] = $this->one($account, $source, $onExisting);
            }

            if ($own) {
                $this->db->commit();
            }

            return $results;
        } catch (\PDOException $e) {
            if ($own && $this->db->inTransaction()) {
                $this->db->rollback();
            }

            throw new RepositoryException(
                'Writing an account batch failed; the batch was rolled back.',
                layer:    'repository.import',
                context:  ['size' => \count($batch)],
                previous: $e,
            );
        }
    }

    public function describe(): string
    {
        return 'sql table ' . self::TABLE;
    }

    private function one(ImportedAccount $a, string $source, OnExisting $onExisting): WriteResult
    {
        $t    = SqlQuoting::ident($this->db, self::TABLE);
        $held = $this->db->queryOne(
            "SELECT 1 AS present FROM {$t} WHERE source = :source AND source_id = :id",
            ['source' => $source, 'id' => $a->sourceId],
        ) !== null;

        $row = [
            'source'              => $source,
            'source_id'           => $a->sourceId,
            'email'               => $a->email,
            'display_name'        => $a->displayName,
            'phone'               => $a->phone,
            'email_verified'      => $a->emailVerified ? 1 : 0,
            'disabled'            => $a->disabled ? 1 : 0,
            'password_algorithm'  => $a->password?->algorithm,
            'password_hash'       => $a->password?->hash,
            'password_salt'       => $a->password?->salt,
            'password_parameters' => $a->password === null || $a->password->parameters === []
                ? null
                : json_encode($a->password->parameters, \JSON_THROW_ON_ERROR),
            'source_created_at'   => $a->createdAt,
            'imported_at'         => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ];

        if ($held) {
            return match ($onExisting) {
                OnExisting::Fail    => WriteResult::of(
                    WriteOutcome::Collision,
                    'import_accounts already holds this (source, source_id), and this run did not write it.',
                ),
                OnExisting::Skip    => WriteResult::of(WriteOutcome::Skipped),
                OnExisting::Replace => $this->replace($row),
            };
        }

        if ($this->db->upsert(self::TABLE, $row, ['source', 'source_id'], []) === 0) {
            return WriteResult::of(WriteOutcome::Collision, 'import_accounts gained this key while the batch was being written.');
        }

        return WriteResult::of(WriteOutcome::Written);
    }

    /** @param array<string,mixed> $row */
    private function replace(array $row): WriteResult
    {
        $this->db->upsert(self::TABLE, $row, ['source', 'source_id']);

        return WriteResult::of(WriteOutcome::Replaced);
    }
}
