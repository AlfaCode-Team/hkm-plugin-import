<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\Import\Application\Ports\DestinationWrite;
use Plugins\Import\Application\Ports\ImportDestination;
use Plugins\Import\Application\Ports\WriteOutcome;
use Plugins\Import\Application\Ports\WriteResult;
use Plugins\Import\Domain\OnExisting;
use Plugins\Import\Domain\SchemaViolation;
use Plugins\Import\Domain\TableSchema;

/**
 * Writes rows through DatabasePort into tables that ALREADY EXIST.
 *
 * It does not create tables, because it would have to invent column types, and
 * that is the schema inference this plugin refuses to do. The tables come from
 * the application's own migrations; the {@see TableSchema} supplied here says
 * what each column holds so every value is coerced strictly, not guessed.
 *
 * Each batch is ONE transaction, on ONE DatabasePort instance — the database
 * plugin's port is transient (every make() is a new PDO), so a transaction only
 * holds if this object keeps the single instance it was given. A failed
 * statement rolls the whole batch back and stops the run: on PostgreSQL a
 * failed statement poisons the transaction anyway, and carrying on would write
 * the rest of the batch into nothing.
 *
 * A record is a COLLISION when its key is already present and the run was not
 * told it owned those rows. Checked by a read first, and again by the insert
 * itself (`upsert` with no update columns affects zero rows on a conflict), so
 * a row that appears between the two is still caught.
 */
final class SqlDestination implements ImportDestination
{
    /** @param array<string,TableSchema> $schemas table => declared schema */
    public function __construct(
        private readonly DatabasePort $db,
        private readonly array $schemas,
    ) {}

    public function reservedFields(): array
    {
        return [];
    }

    public function write(array $batch, OnExisting $onExisting): array
    {
        $own = !$this->db->inTransaction();

        try {
            if ($own) {
                $this->db->beginTransaction();
            }

            $results = [];

            foreach ($batch as $write) {
                $results[] = $this->one($write, $onExisting);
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
                'Writing an import batch failed; the batch was rolled back.',
                layer:    'repository.import',
                context:  ['first' => $batch[0]->origin ?? null, 'size' => \count($batch)],
                previous: $e,
            );
        }
    }

    public function describe(): string
    {
        return 'sql tables: ' . (implode(', ', array_keys($this->schemas)) ?: '(none declared)');
    }

    private function one(DestinationWrite $write, OnExisting $onExisting): WriteResult
    {
        $schema = $this->schemas[$write->collection] ?? null;

        if ($schema === null) {
            return WriteResult::refused(\sprintf(
                'No declared schema for table "%s". Declare it in the --schema file; the table is not created and its columns are not guessed.',
                $write->collection,
            ));
        }

        try {
            $row = $schema->bind($schema->coerce($write->fields));
            $id  = $schema->columns[$schema->primaryKey]->coerce($write->id, $schema->primaryKey);
        } catch (SchemaViolation $e) {
            return WriteResult::refused($e->getMessage());
        }

        $row  = [$schema->primaryKey => $schema->columns[$schema->primaryKey]->bind($id)] + $row;
        $t    = SqlQuoting::ident($this->db, $schema->table);
        $pk   = SqlQuoting::ident($this->db, $schema->primaryKey);
        $held = $this->db->queryOne("SELECT 1 AS present FROM {$t} WHERE {$pk} = :id", ['id' => $row[$schema->primaryKey]]) !== null;

        if ($held) {
            return match ($onExisting) {
                OnExisting::Fail    => WriteResult::of(
                    WriteOutcome::Collision,
                    \sprintf('Table "%s" already holds a row with %s = %s, and this run did not write it.', $schema->table, $schema->primaryKey, $write->id),
                ),
                OnExisting::Skip    => WriteResult::of(WriteOutcome::Skipped),
                OnExisting::Replace => $this->replace($schema, $row),
            };
        }

        // Insert-if-absent: zero affected rows means someone else's row got there first.
        if ($this->db->upsert($schema->table, $row, [$schema->primaryKey], []) === 0) {
            return WriteResult::of(
                WriteOutcome::Collision,
                \sprintf('Table "%s" gained a row with %s = %s while this batch was being written.', $schema->table, $schema->primaryKey, $write->id),
            );
        }

        return WriteResult::of(WriteOutcome::Written);
    }

    /** @param array<string,mixed> $row */
    private function replace(TableSchema $schema, array $row): WriteResult
    {
        $this->db->upsert($schema->table, $row, [$schema->primaryKey]);

        return WriteResult::of(WriteOutcome::Replaced);
    }
}
