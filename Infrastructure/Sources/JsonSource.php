<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Sources;

use Plugins\Import\Application\Ports\ImportSource;
use Plugins\Import\Domain\ImportRecord;
use Plugins\Import\Domain\SchemaViolation;
use Plugins\Import\Domain\SourcePath;
use Plugins\Import\Domain\TableSchema;

/**
 * A JSON file: one array of objects, or NDJSON (one object per line).
 *
 * JSON already carries types — a number is a number, `null` is null — so no
 * schema is REQUIRED to read it, and none is inferred. A schema may still be
 * given, and then it is strict, for a SQL destination or to catch a field that
 * is a number in one object and a string in another.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * Array mode holds the whole file in memory. NDJSON does not.
 * ────────────────────────────────────────────────────────────────────────────
 * `json_decode` has no streaming mode, so array mode refuses a file larger than
 * IMPORT_JSON_MAX_BYTES and says to use NDJSON instead, rather than exhausting
 * memory ten minutes in.
 *
 * The id is taken from `$idField` and removed from the body (DocumentStorePort
 * forbids `id`/`_id` in a body). It must be a string or an integer — a float or
 * bool id is refused, because `1.0` and `1` would be one record by accident.
 */
final class JsonSource implements ImportSource
{
    public function __construct(
        private readonly string $path,
        private readonly string $collection,
        private readonly string $idField = 'id',
        private readonly bool $ndjson = false,
        private readonly ?TableSchema $schema = null,
        private readonly int $maxBytes = 268_435_456,
    ) {
        if ($schema !== null && $schema->primaryKey !== $idField) {
            throw new \InvalidArgumentException(\sprintf(
                'The schema names "%s" as the primary key but the id field is "%s".',
                $schema->primaryKey,
                $idField,
            ));
        }
    }

    public function records(): iterable
    {
        if ($this->ndjson) {
            yield from $this->lines();

            return;
        }

        yield from $this->array();
    }

    public function describe(): string
    {
        return 'json file=' . basename($this->path) . ' format=' . ($this->ndjson ? 'ndjson' : 'array') . ' collection=' . $this->collection;
    }

    /** @return \Generator<int, ImportRecord> */
    private function array(): \Generator
    {
        $size = @filesize($this->path);

        if ($size === false) {
            throw new \RuntimeException('Cannot read the JSON file: ' . basename($this->path));
        }

        if ($size > $this->maxBytes) {
            throw new \RuntimeException(\sprintf(
                'The JSON file is %d bytes, over IMPORT_JSON_MAX_BYTES (%d). An array has to be decoded '
                . 'whole; convert it to NDJSON (one object per line) and use --format=ndjson.',
                $size,
                $this->maxBytes,
            ));
        }

        try {
            $data = json_decode((string) file_get_contents($this->path), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('The JSON file is not valid JSON: ' . $e->getMessage());
        }

        if (!\is_array($data) || !array_is_list($data)) {
            throw new \RuntimeException('The JSON file must contain one array of objects at its top level.');
        }

        foreach ($data as $i => $item) {
            yield $this->record($item, $i + 1);
        }
    }

    /** @return \Generator<int, ImportRecord> */
    private function lines(): \Generator
    {
        $handle = @fopen($this->path, 'rb');

        if ($handle === false) {
            throw new \RuntimeException('Cannot open the JSON file for reading: ' . basename($this->path));
        }

        try {
            $n = 0;

            while (($line = fgets($handle)) !== false) {
                $line = trim($line);

                if ($line === '') {
                    continue;
                }

                $n++;

                try {
                    $item = json_decode($line, true, 512, \JSON_THROW_ON_ERROR);
                } catch (\JsonException $e) {
                    yield new ImportRecord(
                        SourcePath::of([$this->collection, '(line ' . $n . ')']),
                        [],
                        true,
                        \sprintf('Line %d is not valid JSON: %s', $n, $e->getMessage()),
                    );

                    continue;
                }

                yield $this->record($item, $n);
            }
        } finally {
            fclose($handle);
        }
    }

    private function record(mixed $item, int $n): ImportRecord
    {
        $unaddressed = SourcePath::of([$this->collection, '(item ' . $n . ')']);

        if (!\is_array($item) || ($item !== [] && array_is_list($item))) {
            return new ImportRecord($unaddressed, [], true, \sprintf('Item %d is not an object.', $n));
        }

        $id = $item[$this->idField] ?? null;

        if (!\is_string($id) && !\is_int($id)) {
            return new ImportRecord($unaddressed, [], true, \sprintf(
                'Item %d has no usable "%s": it must be a string or an integer (a float or boolean id would make 1.0 and 1 one record).',
                $n,
                $this->idField,
            ));
        }

        if ((string) $id === '') {
            return new ImportRecord($unaddressed, [], true, \sprintf('Item %d has an empty "%s".', $n, $this->idField));
        }

        unset($item[$this->idField]);
        $path   = SourcePath::of([$this->collection, (string) $id]);
        $origin = $path->toString() . ' (item ' . $n . ')';   // see ImportRecord::$origin

        if ($this->schema === null) {
            return new ImportRecord($path, $item, origin: $origin);
        }

        try {
            return new ImportRecord($path, $this->schema->coerce($item), origin: $origin);
        } catch (SchemaViolation $e) {
            return new ImportRecord($path, [], true, \sprintf('Item %d: %s', $n, $e->getMessage()), $origin);
        }
    }
}
