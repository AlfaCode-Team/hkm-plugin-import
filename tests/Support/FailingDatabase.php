<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DriverAware;

/** Delegates to a real DatabasePort, but throws a PDOException on the Nth upsert. */
final class FailingDatabase implements DatabasePort, DriverAware
{
    private int $upserts = 0;

    public function __construct(private readonly DatabasePort $inner, private readonly int $failOnUpsert) {}

    public function driver(): string
    {
        return $this->inner instanceof DriverAware ? $this->inner->driver() : 'sqlite';
    }

    public function query(string $sql, array $params = []): array
    {
        return $this->inner->query($sql, $params);
    }

    public function queryOne(string $sql, array $params = []): ?array
    {
        return $this->inner->queryOne($sql, $params);
    }

    public function execute(string $sql, array $params = []): int
    {
        return $this->inner->execute($sql, $params);
    }

    public function upsert(string $table, array $values, array $conflictColumns, ?array $updateColumns = null): int
    {
        if (++$this->upserts === $this->failOnUpsert) {
            throw new \PDOException('simulated constraint failure');
        }

        return $this->inner->upsert($table, $values, $conflictColumns, $updateColumns);
    }

    public function lastInsertId(?string $sequence = null): string
    {
        return $this->inner->lastInsertId($sequence);
    }

    public function beginTransaction(): void
    {
        $this->inner->beginTransaction();
    }

    public function commit(): void
    {
        $this->inner->commit();
    }

    public function rollback(): void
    {
        $this->inner->rollback();
    }

    public function inTransaction(): bool
    {
        return $this->inner->inTransaction();
    }
}
