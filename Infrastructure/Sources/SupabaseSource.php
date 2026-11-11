<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Sources;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException;
use Plugins\Import\Application\Ports\ImportSource;
use Plugins\Import\Application\Ports\SupabaseReader;
use Plugins\Import\Domain\ColumnType;
use Plugins\Import\Domain\ImportRecord;
use Plugins\Import\Domain\SchemaViolation;
use Plugins\Import\Domain\SourcePath;

/**
 * Rows of Supabase (Postgres) tables.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * THE SCHEMA IS READ, NOT INFERRED
 * ════════════════════════════════════════════════════════════════════════════
 *
 * Postgres has a catalogue, so the type of every column is a fact
 * (`information_schema.columns`), not something to guess from the first rows.
 * Each value is coerced to the type the catalogue DECLARES, strictly.
 *
 * A column whose type has no faithful mapping here (arrays, `inet`, ranges, enums,
 * `timestamp without time zone` — which has no zone to convert from) is carried
 * RAW, as the driver returned it, and listed by {@see rawColumns()} so the
 * operator sees which columns were not interpreted. Nothing is silently typed
 * from a guess, and nothing is dropped.
 *
 * `bytea` is the exception: it cannot travel through DocumentStorePort or a
 * bound SQL string as text, so a row with a non-null bytea is refused
 * (record-level) rather than corrupted.
 */
final class SupabaseSource implements ImportSource
{
    private const TYPES = [
        'smallint'                    => ColumnType::Int,
        'integer'                     => ColumnType::Int,
        'bigint'                      => ColumnType::Int,
        'real'                        => ColumnType::Float,
        'double precision'            => ColumnType::Float,
        'numeric'                     => ColumnType::Decimal,
        'boolean'                     => ColumnType::Bool,
        'json'                        => ColumnType::Json,
        'jsonb'                       => ColumnType::Json,
        'text'                        => ColumnType::String,
        'character varying'           => ColumnType::String,
        'character'                   => ColumnType::String,
        'uuid'                        => ColumnType::String,
        'citext'                      => ColumnType::String,
        'name'                        => ColumnType::String,
        'timestamp with time zone'    => ColumnType::DateTime,
        'date'                        => ColumnType::DateTime,
    ];

    /** @var array<string, array<string,ColumnType|null>> table => column => type (null = raw) */
    private array $typeCache = [];

    /**
     * @param list<string> $tables
     */
    public function __construct(
        private readonly SupabaseReader $reader,
        private readonly array $tables,
        private readonly string $schema = 'public',
        private readonly int $pageSize = 500,
    ) {
        if ($tables === []) {
            throw new \InvalidArgumentException('Name at least one table to import. There is no "all tables" mode: a Supabase database holds extension and internal tables nobody meant to copy.');
        }
    }

    public function records(): iterable
    {
        foreach ($this->tables as $table) {
            $types = $this->typesOf($table);
            $key   = $this->keyOf($table);

            foreach (KeysetRows::of($this->reader, $this->schema, $table, $key, $this->pageSize) as $row) {
                yield $this->record($table, $key, $types, $row);
            }
        }
    }

    /**
     * Columns of one table that are carried raw, because no mapping is faithful.
     *
     * @return list<string>
     */
    public function rawColumns(string $table): array
    {
        return array_keys(array_filter($this->typesOf($table), static fn (?ColumnType $t): bool => $t === null));
    }

    public function describe(): string
    {
        return \sprintf('%s schema=%s tables=%s', $this->reader->describe(), $this->schema, implode(',', $this->tables));
    }

    private function keyOf(string $table): string
    {
        $pk = $this->reader->primaryKey($this->schema, $table);

        if (\count($pk) !== 1) {
            throw new GatewayException(
                \sprintf(
                    'Table "%s.%s" has %s primary key. Keyset paging needs exactly one key column, and '
                    . 'paging a table without one by OFFSET is the thing this importer refuses to do.',
                    $this->schema,
                    $table,
                    $pk === [] ? 'no' : 'a composite',
                ),
                layer: 'gateway.import.supabase',
            );
        }

        return $pk[0];
    }

    /** @return array<string,ColumnType|null> */
    private function typesOf(string $table): array
    {
        if (isset($this->typeCache[$table])) {
            return $this->typeCache[$table];
        }

        $columns = $this->reader->columns($this->schema, $table);

        if ($columns === []) {
            throw new GatewayException(
                \sprintf('Table "%s.%s" does not exist or has no visible columns.', $this->schema, $table),
                layer: 'gateway.import.supabase',
            );
        }

        $types = [];

        foreach ($columns as $column) {
            $types[$column['name']] = self::TYPES[$column['type']] ?? null;
        }

        return $this->typeCache[$table] = $types;
    }

    /**
     * @param array<string,ColumnType|null> $types
     * @param array<string,mixed>           $row
     */
    private function record(string $table, string $key, array $types, array $row): ImportRecord
    {
        $path = SourcePath::of([$table, (string) $row[$key]]);
        $out  = [];

        foreach ($row as $column => $value) {
            if ($column === $key) {
                continue;
            }

            if (\is_resource($value)) {
                return new ImportRecord($path, [], true, \sprintf(
                    'Column "%s" holds binary data (bytea), which cannot be carried as text without corrupting it. Exclude the column.',
                    $column,
                ));
            }

            $type = $types[$column] ?? null;

            if ($value === null || $type === null) {
                $out[$column] = $value;

                continue;
            }

            try {
                $out[$column] = $type->coerce($value, $column);
            } catch (SchemaViolation $e) {
                return new ImportRecord($path, [], true, $e->getMessage());
            }
        }

        return new ImportRecord($path, $out);
    }
}
