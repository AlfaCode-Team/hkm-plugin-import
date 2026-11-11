<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Sources;

use Plugins\Import\Application\Ports\ImportSource;
use Plugins\Import\Domain\ImportRecord;
use Plugins\Import\Domain\SchemaViolation;
use Plugins\Import\Domain\SourcePath;
use Plugins\Import\Domain\TableSchema;

/**
 * A CSV file, streamed one row at a time.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * A CSV HAS NO TYPES, SO YOU MUST SAY WHAT YOU WANT
 * ════════════════════════════════════════════════════════════════════════════
 *
 * Every cell is text. Turning "007" into an integer, "1e3" into a float or
 * "2024-02-30" into a date is a decision, and making it by inspecting the first
 * N rows is how a column that is numeric for 10,000 rows and "N/A" on row
 * 10,001 produces an import that works in the test and fails in production.
 * So the constructor REFUSES to run unless it is given either
 *
 *   - a declared {@see TableSchema}: every cell is coerced strictly to its
 *     declared type, and a cell that does not fit fails ITS ROW, named; or
 *   - `untyped: true`: every cell is carried as the exact string it was.
 *
 * There is no default between the two, and no mode that looks at the data.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * The rest of the decisions, each a way to merge or lose a record
 * ────────────────────────────────────────────────────────────────────────────
 *  - A DUPLICATE or EMPTY header name fails the whole file. Reading it would
 *    make one column silently overwrite another.
 *  - The id is the cell, byte for byte. It is not trimmed or case-folded, so
 *    "A1" and "a1 " stay two records (or collide, visibly, in the ledger).
 *  - A row with the wrong number of cells fails itself. It is not padded or cut.
 *  - An empty cell is NULL only for a column the schema declares nullable and
 *    not of type string; otherwise it is the empty string, or an error.
 *  - A blank line is not a record and is skipped. Nothing else is skipped.
 */
final class CsvSource implements ImportSource
{
    /**
     * @param string  $collection  destination collection/table name the rows belong to
     * @param ?string $idColumn    header naming the id column; null only with `lineIds`
     * @param bool    $lineIds     use the row number as the id — an explicit opt-in to
     *                             ids the file does not contain
     */
    public function __construct(
        private readonly string $path,
        private readonly string $collection,
        private readonly ?string $idColumn = null,
        private readonly ?TableSchema $schema = null,
        private readonly bool $untyped = false,
        private readonly bool $lineIds = false,
        private readonly string $delimiter = ',',
        private readonly string $enclosure = '"',
    ) {
        if ($schema === null && !$untyped) {
            throw new \InvalidArgumentException(
                'A CSV import needs --schema=<file> describing the columns, or --untyped to carry every cell '
                . 'as the string it is. It will not guess types from the data: a guess made from the first '
                . 'rows is wrong for the later ones, and only fails once the import is in production.',
            );
        }

        if ($schema !== null && $untyped) {
            throw new \InvalidArgumentException('--schema and --untyped contradict each other. Choose one.');
        }

        if ($idColumn === null && !$lineIds) {
            throw new \InvalidArgumentException(
                'Name the id column (--id-column=<header>), or pass --line-ids to use row numbers explicitly. '
                . 'Ids are never generated behind your back.',
            );
        }

        if ($idColumn !== null && $lineIds) {
            throw new \InvalidArgumentException('--id-column and --line-ids contradict each other. Choose one.');
        }

        if ($schema !== null && $idColumn !== null && $schema->primaryKey !== $idColumn) {
            throw new \InvalidArgumentException(\sprintf(
                'The schema names "%s" as the primary key but --id-column is "%s".',
                $schema->primaryKey,
                $idColumn,
            ));
        }

        if (\strlen($delimiter) !== 1 || \strlen($enclosure) !== 1) {
            throw new \InvalidArgumentException('The CSV delimiter and enclosure must each be exactly one byte.');
        }
    }

    public function records(): iterable
    {
        $handle = @fopen($this->path, 'rb');

        if ($handle === false) {
            throw new \RuntimeException('Cannot open the CSV file for reading: ' . basename($this->path));
        }

        try {
            $header = $this->header($handle);
            $row    = 0;

            while (($cells = fgetcsv($handle, null, $this->delimiter, $this->enclosure, '')) !== false) {
                if ($cells === [null]) {
                    continue; // a blank line
                }

                $row++;

                yield $this->record($header, $cells, $row);
            }
        } finally {
            fclose($handle);
        }
    }

    public function describe(): string
    {
        return 'csv file=' . basename($this->path) . ' collection=' . $this->collection;
    }

    /**
     * @param resource $handle
     * @return list<string>
     */
    private function header($handle): array
    {
        $line = fgetcsv($handle, null, $this->delimiter, $this->enclosure, '');

        if ($line === false || $line === [null]) {
            throw new \RuntimeException('The CSV file is empty: there is no header row.');
        }

        // A UTF-8 byte-order mark on the first cell would otherwise become part
        // of the first column's name and make it match nothing.
        $line[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $line[0]) ?? (string) $line[0];

        $seen = [];

        foreach ($line as $i => $name) {
            $name = (string) $name;

            if ($name === '') {
                throw new \RuntimeException(\sprintf('CSV header column %d has no name.', $i + 1));
            }

            if (isset($seen[$name])) {
                throw new \RuntimeException(\sprintf(
                    'CSV header name "%s" appears twice. Reading it would let one column silently overwrite the other.',
                    $name,
                ));
            }

            $seen[$name] = true;
        }

        if ($this->idColumn !== null && !isset($seen[$this->idColumn])) {
            throw new \RuntimeException(\sprintf('The id column "%s" is not in the CSV header.', $this->idColumn));
        }

        if ($this->schema !== null) {
            foreach ($line as $name) {
                if (!isset($this->schema->columns[(string) $name])) {
                    throw new \RuntimeException(\sprintf(
                        'CSV column "%s" is not declared in the schema. It is refused rather than dropped.',
                        $name,
                    ));
                }
            }
        }

        return array_values(array_map('strval', $line));
    }

    /**
     * @param list<string>       $header
     * @param array<int,?string> $cells
     */
    private function record(array $header, array $cells, int $row): ImportRecord
    {
        if (\count($cells) !== \count($header)) {
            return new ImportRecord(
                SourcePath::of([$this->collection, '(row ' . $row . ')']),
                [],
                true,
                \sprintf('Row %d has %d cells but the header has %d. It is not padded or truncated.', $row, \count($cells), \count($header)),
            );
        }

        $assoc = array_combine($header, array_map('strval', $cells));

        if ($this->lineIds) {
            $id = (string) $row;
        } else {
            $id = $assoc[$this->idColumn];
            unset($assoc[$this->idColumn]);
        }

        if ($id === '') {
            return new ImportRecord(
                SourcePath::of([$this->collection, '(row ' . $row . ')']),
                [],
                true,
                \sprintf('Row %d has an empty id.', $row),
            );
        }

        $path   = SourcePath::of([$this->collection, $id]);
        // The path is built from the id cell, so two rows sharing an id share a
        // path. The origin is what tells them apart for the collision check.
        $origin = $path->toString() . ' (row ' . $row . ')';

        if ($this->schema === null) {
            return new ImportRecord($path, $assoc, origin: $origin);
        }

        try {
            return new ImportRecord($path, $this->schema->coerce($assoc, emptyStringIsNull: true), origin: $origin);
        } catch (SchemaViolation $e) {
            return new ImportRecord($path, [], true, \sprintf('Row %d: %s', $row, $e->getMessage()), $origin);
        }
    }
}
