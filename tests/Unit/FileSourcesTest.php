<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Unit;

use PHPUnit\Framework\TestCase;
use Plugins\Import\Domain\ImportRecord;
use Plugins\Import\Domain\TableSchema;
use Plugins\Import\Infrastructure\Sources\CsvSource;
use Plugins\Import\Infrastructure\Sources\JsonSource;

final class FileSourcesTest extends TestCase
{
    /** @var list<string> */
    private array $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
    }

    private function file(string $content): string
    {
        $f = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($f, $content);
        $this->tmp[] = $f;

        return $f;
    }

    /** @return list<ImportRecord> */
    private function all(iterable $records): array
    {
        return iterator_to_array($records, false);
    }

    private function schema(): TableSchema
    {
        return TableSchema::fromArray('people', ['primaryKey' => 'id', 'columns' => [
            'id'     => 'string',
            'name'   => 'string',
            'age'    => ['type' => 'int', 'nullable' => true],
            'active' => 'bool',
        ]]);
    }

    // ── CSV: the schema is required, and never inferred ────────────────────

    public function test_csv_refuses_to_run_without_a_schema_or_an_explicit_untyped(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('will not guess types');

        new CsvSource($this->file("id,a\n1,2\n"), 'people', idColumn: 'id');
    }

    public function test_csv_schema_and_untyped_together_are_a_contradiction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CsvSource($this->file("id\n1\n"), 'people', idColumn: 'id', schema: $this->schema(), untyped: true);
    }

    public function test_csv_needs_an_id_decision_and_never_makes_ids_up(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('never generated');

        new CsvSource($this->file("a\n1\n"), 'people', untyped: true);
    }

    public function test_untyped_csv_carries_every_cell_as_the_exact_string(): void
    {
        $recs = $this->all((new CsvSource(
            $this->file("id,code,amount,flag\nA1,007,1e3,TRUE\n"),
            'people',
            idColumn: 'id',
            untyped: true,
        ))->records());

        self::assertSame(['code' => '007', 'amount' => '1e3', 'flag' => 'TRUE'], $recs[0]->fields);
        self::assertSame('A1', $recs[0]->path->id());
    }

    public function test_typed_csv_coerces_to_the_declared_types_strictly(): void
    {
        $recs = $this->all((new CsvSource(
            $this->file("id,name,age,active\n1,Ada,36,true\n2,Bo,,0\n"),
            'people',
            idColumn: 'id',
            schema: $this->schema(),
        ))->records());

        self::assertSame(['name' => 'Ada', 'age' => 36, 'active' => true], $recs[0]->fields);
        self::assertSame(['name' => 'Bo', 'age' => null, 'active' => false], $recs[1]->fields, 'empty cell is NULL only where the schema says nullable');
    }

    /**
     * The inference failure: row 3 does not fit what rows 1 and 2 looked like.
     * With a declared schema it fails ITS row, by name — not the whole import
     * and not some later database write.
     */
    public function test_a_row_that_does_not_fit_the_declared_type_fails_that_row_only(): void
    {
        $recs = $this->all((new CsvSource(
            $this->file("id,name,age,active\n1,A,10,1\n2,B,20,1\n3,C,N/A,1\n4,D,40,1\n"),
            'people',
            idColumn: 'id',
            schema: $this->schema(),
        ))->records());

        self::assertCount(4, $recs);
        self::assertNull($recs[1]->problem);
        self::assertNotNull($recs[2]->problem);
        self::assertStringContainsString('"age"', (string) $recs[2]->problem);
        self::assertStringContainsString('Row 3', (string) $recs[2]->problem);
        self::assertNull($recs[3]->problem);
    }

    public function test_a_duplicate_header_name_fails_the_whole_file(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('appears twice');

        $this->all((new CsvSource($this->file("id,a,a\n1,2,3\n"), 'p', idColumn: 'id', untyped: true))->records());
    }

    public function test_an_empty_header_name_fails_the_whole_file(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->all((new CsvSource($this->file("id,,b\n1,2,3\n"), 'p', idColumn: 'id', untyped: true))->records());
    }

    public function test_a_utf8_bom_does_not_corrupt_the_first_column_name(): void
    {
        $recs = $this->all((new CsvSource($this->file("\xEF\xBB\xBFid,name\n1,Ada\n"), 'p', idColumn: 'id', untyped: true))->records());

        self::assertSame('1', $recs[0]->path->id());
        self::assertNull($recs[0]->problem);
    }

    public function test_a_column_missing_from_the_schema_is_refused_not_dropped(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not declared in the schema');

        $this->all((new CsvSource($this->file("id,name,extra\n1,A,x\n"), 'people', idColumn: 'id', schema: $this->schema()))->records());
    }

    public function test_a_row_with_the_wrong_number_of_cells_fails_itself_and_is_not_padded(): void
    {
        $recs = $this->all((new CsvSource($this->file("id,a,b\n1,x\n2,y,z\n"), 'p', idColumn: 'id', untyped: true))->records());

        self::assertStringContainsString('2 cells but the header has 3', (string) $recs[0]->problem);
        self::assertNull($recs[1]->problem);
    }

    public function test_ids_are_the_cell_byte_for_byte_never_trimmed_or_folded(): void
    {
        $recs = $this->all((new CsvSource($this->file("id,v\nA1,x\n\"a1 \",y\n"), 'p', idColumn: 'id', untyped: true))->records());

        self::assertSame(['A1', 'a1 '], [$recs[0]->path->id(), $recs[1]->path->id()]);
    }

    public function test_an_empty_id_fails_the_row(): void
    {
        $recs = $this->all((new CsvSource($this->file("id,v\n,x\n"), 'p', idColumn: 'id', untyped: true))->records());

        self::assertStringContainsString('empty id', (string) $recs[0]->problem);
    }

    public function test_line_ids_are_an_explicit_opt_in_and_use_row_numbers(): void
    {
        $recs = $this->all((new CsvSource($this->file("a,b\nx,1\ny,2\n"), 'p', untyped: true, lineIds: true))->records());

        self::assertSame(['1', '2'], [$recs[0]->path->id(), $recs[1]->path->id()]);
        self::assertSame(['a' => 'x', 'b' => '1'], $recs[0]->fields);
    }

    public function test_blank_lines_are_skipped_and_nothing_else_is(): void
    {
        $recs = $this->all((new CsvSource($this->file("id,v\n1,a\n\n2,b\n"), 'p', idColumn: 'id', untyped: true))->records());

        self::assertCount(2, $recs);
    }

    public function test_multiline_quoted_cells_and_a_custom_delimiter_work(): void
    {
        $recs = $this->all((new CsvSource($this->file("id;note\n1;\"line1\nline2\"\n"), 'p', idColumn: 'id', untyped: true, delimiter: ';'))->records());

        self::assertSame("line1\nline2", $recs[0]->fields['note']);
    }

    public function test_an_unreadable_file_and_an_empty_file_are_errors(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->all((new CsvSource($this->file(''), 'p', idColumn: 'id', untyped: true))->records());
    }

    public function test_csv_streams_without_loading_the_file(): void
    {
        $rows = ["id,v"];

        for ($i = 0; $i < 5000; $i++) {
            $rows[] = "{$i},v{$i}";
        }

        $gen = (new CsvSource($this->file(implode("\n", $rows) . "\n"), 'p', idColumn: 'id', untyped: true))->records();

        self::assertInstanceOf(\Generator::class, $gen);
        self::assertSame('0', $gen->current()->path->id());
    }

    // ── JSON ───────────────────────────────────────────────────────────────

    public function test_json_array_carries_native_types_without_any_schema(): void
    {
        $recs = $this->all((new JsonSource(
            $this->file('[{"id":"a","n":1,"f":1.5,"b":true,"x":null,"nested":{"k":[1,2]}}]'),
            'things',
        ))->records());

        self::assertSame(['n' => 1, 'f' => 1.5, 'b' => true, 'x' => null, 'nested' => ['k' => [1, 2]]], $recs[0]->fields);
        self::assertSame('a', $recs[0]->path->id());
    }

    public function test_the_id_field_is_removed_from_the_body(): void
    {
        $recs = $this->all((new JsonSource($this->file('[{"uid":"a","v":1}]'), 't', idField: 'uid'))->records());

        self::assertSame(['v' => 1], $recs[0]->fields);
    }

    public function test_integer_ids_are_fine_and_float_or_bool_ids_are_refused(): void
    {
        $recs = $this->all((new JsonSource($this->file('[{"id":7},{"id":1.0},{"id":true},{"id":""},{"v":1}]'), 't'))->records());

        self::assertNull($recs[0]->problem);
        self::assertSame('7', $recs[0]->path->id());
        foreach ([1, 2, 3, 4] as $i) {
            self::assertNotNull($recs[$i]->problem, "item {$i}");
        }
    }

    public function test_a_non_object_item_fails_itself(): void
    {
        $recs = $this->all((new JsonSource($this->file('[{"id":"a"}, 5, "x", [1,2]]'), 't'))->records());

        self::assertNull($recs[0]->problem);
        foreach ([1, 2, 3] as $i) {
            self::assertStringContainsString('not an object', (string) $recs[$i]->problem);
        }
    }

    public function test_a_top_level_object_is_refused_for_array_mode(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->all((new JsonSource($this->file('{"id":"a"}'), 't'))->records());
    }

    public function test_invalid_json_is_an_error_naming_the_cause(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not valid JSON');
        $this->all((new JsonSource($this->file('[{"id":'), 't'))->records());
    }

    public function test_array_mode_refuses_a_file_over_the_ceiling_and_names_ndjson(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('NDJSON');

        $this->all((new JsonSource($this->file('[{"id":"a"}]'), 't', maxBytes: 5))->records());
    }

    public function test_ndjson_streams_and_a_bad_line_fails_only_that_line(): void
    {
        $recs = $this->all((new JsonSource(
            $this->file("{\"id\":\"a\",\"v\":1}\n\n{broken\n{\"id\":\"b\",\"v\":2}\n"),
            't',
            ndjson: true,
        ))->records());

        self::assertCount(3, $recs);
        self::assertNull($recs[0]->problem);
        self::assertStringContainsString('Line 2 is not valid JSON', (string) $recs[1]->problem);
        self::assertSame('b', $recs[2]->path->id());
    }

    public function test_json_with_a_schema_is_strict_per_item(): void
    {
        $recs = $this->all((new JsonSource(
            $this->file('[{"id":"1","name":"A","age":5,"active":true},{"id":"2","name":"B","age":"old","active":true}]'),
            'people',
            schema: $this->schema(),
        ))->records());

        self::assertNull($recs[0]->problem);
        self::assertStringContainsString('"age"', (string) $recs[1]->problem);
    }

    public function test_the_schema_primary_key_must_match_the_id_field(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new JsonSource($this->file('[]'), 'people', idField: 'uid', schema: $this->schema());
    }

    public function test_rows_sharing_an_id_are_different_origins_even_though_the_path_is_the_same(): void
    {
        $csv = $this->all((new CsvSource($this->file("id,v\nA1,x\nA1,y\n"), 'p', idColumn: 'id', untyped: true))->records());
        $json = $this->all((new JsonSource($this->file('[{"id":1,"a":1},{"id":"1","a":2}]'), 't'))->records());

        self::assertSame($csv[0]->path->toString(), $csv[1]->path->toString());
        self::assertNotSame($csv[0]->origin(), $csv[1]->origin(), 'what the id ledger needs to see two records');
        self::assertSame($json[0]->path->toString(), $json[1]->path->toString(), '1 and "1" are one key');
        self::assertNotSame($json[0]->origin(), $json[1]->origin());
    }
}
