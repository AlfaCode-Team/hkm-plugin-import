<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugins\Import\Domain\ColumnType;
use Plugins\Import\Domain\DestinationNaming;
use Plugins\Import\Domain\IdCollisionException;
use Plugins\Import\Domain\IdLedger;
use Plugins\Import\Domain\IdPolicy;
use Plugins\Import\Domain\SchemaViolation;
use Plugins\Import\Domain\SourcePath;
use Plugins\Import\Domain\TableSchema;
use Plugins\Import\Domain\UnaddressableTarget;

final class DomainTest extends TestCase
{
    // ── SourcePath ─────────────────────────────────────────────────────────

    public function test_path_parity_decides_document_or_collection(): void
    {
        self::assertTrue(SourcePath::fromString('users')->isCollection());
        self::assertTrue(SourcePath::fromString('users/u1')->isDocument());
        self::assertTrue(SourcePath::fromString('users/u1/orders')->isCollection());
        self::assertSame('o1', SourcePath::fromString('users/u1/orders/o1')->id());
    }

    public function test_shape_and_ids_of_a_nested_document(): void
    {
        $p = SourcePath::fromString('users/u1/orders/o1');

        self::assertSame('users/*/orders', $p->shape());
        self::assertSame(['users', 'orders'], $p->collectionNames());
        self::assertSame(['u1', 'o1'], $p->documentIds());
        self::assertSame(2, $p->depth());
    }

    public function test_an_empty_segment_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SourcePath::of(['users', '']);
    }

    // ── IdLedger ───────────────────────────────────────────────────────────

    public function test_ledger_accepts_the_same_origin_twice_and_refuses_a_different_one(): void
    {
        $ledger = new IdLedger();
        $ledger->claim('users' . "\0" . 'a', 'users/a');
        $ledger->claim('users' . "\0" . 'a', 'users/a'); // the same record seen again

        $this->expectException(IdCollisionException::class);
        $ledger->claim('users' . "\0" . 'a', 'other/path');
    }

    public function test_ledger_refuses_to_run_without_its_check_once_full(): void
    {
        $ledger = new IdLedger(2);
        $ledger->claim('a', '1');
        $ledger->claim('b', '2');

        $this->expectException(\OverflowException::class);
        $ledger->claim('c', '3');
    }

    // ── DestinationNaming ──────────────────────────────────────────────────

    public function test_a_root_document_keeps_its_id_verbatim(): void
    {
        $t = (new DestinationNaming())->target(SourcePath::fromString('users/Abc:1%'));

        self::assertSame(['collection' => 'users', 'id' => 'Abc:1%', 'shape' => 'users'], $t);
    }

    /**
     * Failure mode 4, at its source: two orders that share an id under different
     * parents must not share a destination key once flattened.
     */
    public function test_subcollection_documents_with_the_same_id_get_different_destination_ids(): void
    {
        $n = new DestinationNaming();

        $a = $n->target(SourcePath::fromString('users/u1/orders/o1'));
        $b = $n->target(SourcePath::fromString('users/u2/orders/o1'));

        self::assertSame('users__orders', $a['collection']);
        self::assertSame('u1:o1', $a['id']);
        self::assertSame('u2:o1', $b['id']);
    }

    public function test_composite_ids_are_injective_even_when_ids_contain_the_separator(): void
    {
        $n = new DestinationNaming();

        // "a:b" + "c"  versus  "a" + "b:c" would both join to a:b:c without escaping.
        $x = $n->target(SourcePath::of(['users', 'a:b', 'orders', 'c']));
        $y = $n->target(SourcePath::of(['users', 'a', 'orders', 'b:c']));

        self::assertNotSame($x['id'], $y['id']);
        self::assertSame('a%3Ab:c', $x['id']);
    }

    /** @return array<string, array{string}> */
    public static function badIds(): array
    {
        return [
            'dot'        => ['.'],
            'dotdot'     => ['..'],
            'reserved'   => ['__name__'],
            'nul'        => ["a\0b"],
            'too long'   => [str_repeat('a', 1501)],
        ];
    }

    #[DataProvider('badIds')]
    public function test_strict_policy_refuses_an_id_the_destination_cannot_hold_and_does_not_rewrite_it(string $id): void
    {
        $this->expectException(UnaddressableTarget::class);
        (new DestinationNaming(IdPolicy::Strict))->target(SourcePath::of(['users', $id]));
    }

    public function test_rewrite_policy_encodes_reversibly(): void
    {
        $t = (new DestinationNaming(IdPolicy::Rewrite))->target(SourcePath::of(['users', '__name__']));

        self::assertSame('x-' . bin2hex('__name__'), $t['id']);
    }

    public function test_collection_map_renames_explicitly(): void
    {
        $t = (new DestinationNaming(collectionMap: ['Users' => 'users']))->target(SourcePath::fromString('Users/1'));

        self::assertSame('users', $t['collection']);
    }

    // ── ColumnType / TableSchema ───────────────────────────────────────────

    /** @return array<string, array{ColumnType, mixed, mixed}> */
    public static function accepted(): array
    {
        return [
            'int from text'      => [ColumnType::Int, '42', 42],
            'int from whole float' => [ColumnType::Int, 3.0, 3],
            'bool word'          => [ColumnType::Bool, 'TRUE', true],
            'bool 0'             => [ColumnType::Bool, '0', false],
            'float'              => [ColumnType::Float, '1.5', 1.5],
            'decimal keeps text' => [ColumnType::Decimal, '19.990', '19.990'],
            'json text'          => [ColumnType::Json, '{"a":1}', ['a' => 1]],
            'string from int'    => [ColumnType::String, 7, '7'],
        ];
    }

    #[DataProvider('accepted')]
    public function test_a_value_that_fits_is_coerced(ColumnType $type, mixed $in, mixed $out): void
    {
        self::assertSame($out, $type->coerce($in, 'f'));
    }

    /** @return array<string, array{ColumnType, mixed}> */
    public static function rejected(): array
    {
        return [
            'int leading zero'   => [ColumnType::Int, '007'],
            'int negative zero'  => [ColumnType::Int, '-0'],
            'int fraction'       => [ColumnType::Int, 1.5],
            'int past max'       => [ColumnType::Int, '99999999999999999999'],
            'int word'           => [ColumnType::Int, 'N/A'],
            'bool maybe'         => [ColumnType::Bool, 'yes'],
            'float padded'       => [ColumnType::Float, ' 1.5'],
            'decimal from float' => [ColumnType::Decimal, 0.1],
            'json broken'        => [ColumnType::Json, '{a:1}'],
            'datetime relative'  => [ColumnType::DateTime, 'tomorrow'],
            'datetime impossible' => [ColumnType::DateTime, '2024-13-45'],
            'string from bool'   => [ColumnType::String, true],
        ];
    }

    #[DataProvider('rejected')]
    public function test_a_value_that_does_not_fit_is_refused_not_guessed(ColumnType $type, mixed $in): void
    {
        $this->expectException(SchemaViolation::class);
        $type->coerce($in, 'f');
    }

    public function test_datetime_is_normalised_to_utc(): void
    {
        $d = ColumnType::DateTime->coerce('2024-03-01T10:00:00+02:00', 'f');

        self::assertSame('2024-03-01 08:00:00.000000', ColumnType::DateTime->bind($d));
    }

    private function schema(): TableSchema
    {
        return TableSchema::fromArray('users', ['primaryKey' => 'id', 'columns' => [
            'id'    => 'string',
            'name'  => 'string',
            'age'   => ['type' => 'int', 'nullable' => true],
            'meta'  => ['type' => 'json', 'nullable' => true],
        ]]);
    }

    public function test_schema_coerces_and_fills_missing_nullable_columns_with_null(): void
    {
        self::assertSame(['name' => 'A', 'age' => null, 'meta' => null], $this->schema()->coerce(['name' => 'A']));
    }

    public function test_schema_refuses_an_undeclared_field_instead_of_dropping_it(): void
    {
        $this->expectException(SchemaViolation::class);
        $this->expectExceptionMessage('not a declared column');
        $this->schema()->coerce(['name' => 'A', 'surprise' => 1]);
    }

    public function test_schema_refuses_a_missing_required_field(): void
    {
        $this->expectException(SchemaViolation::class);
        $this->expectExceptionMessage('Required field "name" is missing');
        $this->schema()->coerce(['age' => 3]);
    }

    public function test_schema_refuses_null_in_a_non_nullable_column(): void
    {
        $this->expectException(SchemaViolation::class);
        $this->schema()->coerce(['name' => null]);
    }

    public function test_schema_identifiers_are_validated_because_they_reach_sql(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TableSchema::fromArray('users; DROP TABLE x', ['columns' => ['id' => 'string']]);
    }

    public function test_schema_needs_its_primary_key_declared(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TableSchema::fromArray('users', ['primaryKey' => 'uid', 'columns' => ['id' => 'string']]);
    }

    public function test_an_unknown_type_name_is_refused_with_the_allowed_list(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Allowed:');
        TableSchema::fromArray('users', ['columns' => ['id' => 'string', 'x' => 'varchar']]);
    }

    public function test_there_is_no_inference_entry_point(): void
    {
        // The design says there is none. This pins it: adding one means
        // deleting this test on purpose and reading why it was here.
        foreach (['inferFrom', 'infer', 'fromSample', 'guess'] as $name) {
            self::assertFalse(method_exists(TableSchema::class, $name), "TableSchema::{$name}() must not exist");
        }
    }
}
