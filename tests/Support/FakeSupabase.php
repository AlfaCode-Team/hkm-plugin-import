<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Support;

use Plugins\Import\Application\Ports\SupabaseReader;

/**
 * Tables as arrays, served by keyset in deliberately UNEVEN pages. Records every
 * `after` call, so a test can assert that no OFFSET-shaped request exists.
 */
final class FakeSupabase implements SupabaseReader
{
    /** @var list<array{string,string,?string,int}> */
    public array $calls = [];

    /**
     * @param array<string, array{columns: list<array{name:string,type:string,nullable:bool}>, pk: list<string>, rows: list<array<string,mixed>>}> $tables "schema.table" => definition
     * @param list<int> $pageSizes served page sizes, cycled (ignores the requested limit when smaller — never larger)
     */
    public function __construct(private readonly array $tables, private readonly array $pageSizes = [1, 2]) {}

    public function columns(string $schema, string $table): array
    {
        return $this->tables["{$schema}.{$table}"]['columns'] ?? [];
    }

    public function primaryKey(string $schema, string $table): array
    {
        return $this->tables["{$schema}.{$table}"]['pk'] ?? [];
    }

    public function after(string $schema, string $table, string $keyColumn, ?string $after, int $limit): array
    {
        $this->calls[] = [$schema, $table, $after, $limit];

        $rows = $this->tables["{$schema}.{$table}"]['rows'] ?? [];
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $a[$keyColumn], (string) $b[$keyColumn]));

        if ($after !== null) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => strcmp((string) $r[$keyColumn], $after) > 0));
        }

        $size = $this->pageSizes[\count($this->calls) % \count($this->pageSizes)];

        return \array_slice($rows, 0, min($limit, $size));
    }

    public function identity(): string
    {
        return 'fake/db';
    }

    public function describe(): string
    {
        return 'fake supabase';
    }
}
