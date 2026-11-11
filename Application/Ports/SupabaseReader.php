<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Ports;

interface SupabaseReader
{
    /**
     * The table's columns, from the database catalogue — authoritative, not
     * inferred from rows.
     *
     * @return list<array{name: string, type: string, nullable: bool}>
     */
    public function columns(string $schema, string $table): array;

    /** @return list<string> primary-key columns, in key order */
    public function primaryKey(string $schema, string $table): array;

    /**
     * Keyset page: rows whose key is strictly after `$after`, in key order.
     * There is no OFFSET anywhere in this interface.
     *
     * @return list<array<string,mixed>>
     */
    public function after(string $schema, string $table, string $keyColumn, ?string $after, int $limit): array;

    /**
     * A stable, credential-free name for WHICH database this is (`host/dbname`),
     * used to keep accounts from two Supabase projects apart in one table.
     */
    public function identity(): string;

    public function describe(): string;
}
