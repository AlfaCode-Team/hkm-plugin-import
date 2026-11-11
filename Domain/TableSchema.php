<?php

declare(strict_types=1);

namespace Plugins\Import\Domain;

/**
 * A DECLARED schema for one collection or table.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * THERE IS NO inferFrom(). THAT IS THE DESIGN.
 * ════════════════════════════════════════════════════════════════════════════
 *
 * Appwrite's Firestore importer builds its column list from the first document
 * that mentions each field (`if (!isset($rowSchema[$key])) $rowSchema[$key] =
 * convertColumn(...)`). A field that is an integer in row 1 and a string in row
 * 50,000 gets an integer column, and row 50,000 fails — in production, after
 * the schema is already created. Any sample-based inference has this shape, so
 * none is offered: a schema is READ from an authoritative catalogue (Postgres's
 * information_schema) or DECLARED by the operator, or values are carried
 * untyped. There is no fourth way.
 */
final readonly class TableSchema
{
    private const IDENT = '/^[A-Za-z_][A-Za-z0-9_]{0,62}$/';

    /**
     * @param array<string,ColumnType> $columns
     * @param array<string,bool>       $nullable column => may be null
     */
    private function __construct(
        public string $table,
        public string $primaryKey,
        public array $columns,
        public array $nullable,
    ) {}

    /**
     * @param array{primaryKey?: string, columns: array<string, string|array{type: string, nullable?: bool}>} $spec
     */
    public static function fromArray(string $table, array $spec): self
    {
        self::assertIdent($table, 'table');

        $pk = $spec['primaryKey'] ?? 'id';
        self::assertIdent($pk, 'primary key');

        $columns  = [];
        $nullable = [];

        foreach ($spec['columns'] ?? [] as $name => $def) {
            $name = (string) $name;
            self::assertIdent($name, 'column');

            $typeName = \is_array($def) ? (string) ($def['type'] ?? '') : (string) $def;
            $type     = ColumnType::tryFrom($typeName);

            if ($type === null) {
                throw new \InvalidArgumentException(\sprintf(
                    'Column "%s.%s" declares type "%s". Allowed: %s.',
                    $table,
                    $name,
                    $typeName,
                    implode(', ', array_map(static fn (ColumnType $t): string => $t->value, ColumnType::cases())),
                ));
            }

            $columns[$name]  = $type;
            $nullable[$name] = \is_array($def) && ($def['nullable'] ?? false) === true;
        }

        if ($columns === []) {
            throw new \InvalidArgumentException("Table \"{$table}\" declares no columns. A schema with none would accept nothing.");
        }

        if (!isset($columns[$pk])) {
            throw new \InvalidArgumentException("Table \"{$table}\" names \"{$pk}\" as its primary key but does not declare that column.");
        }

        $nullable[$pk] = false;

        return new self($table, $pk, $columns, $nullable);
    }

    /**
     * Coerce every field of a record to its declared native type.
     *
     * @param array<string,mixed> $fields  without the primary key
     * @return array<string,mixed>
     *
     * @throws SchemaViolation an undeclared field, a missing required one, or a value of the wrong type
     */
    public function coerce(array $fields, bool $emptyStringIsNull = false): array
    {
        $out = [];

        foreach ($fields as $name => $value) {
            if (!isset($this->columns[$name]) || $name === $this->primaryKey) {
                throw new SchemaViolation(\sprintf(
                    'Field "%s" is not a declared column of "%s". It is refused rather than dropped, '
                    . 'because a dropped field is data that is gone and not reported.',
                    $name,
                    $this->table,
                ));
            }

            $type = $this->columns[$name];

            if ($value === null || ($emptyStringIsNull && $value === '' && $type !== ColumnType::String)) {
                if (!$this->nullable[$name]) {
                    throw new SchemaViolation(\sprintf('Field "%s" is not nullable but holds no value.', $name));
                }

                $out[$name] = null;

                continue;
            }

            $out[$name] = $type->coerce($value, $name);
        }

        foreach ($this->columns as $name => $_) {
            if ($name === $this->primaryKey || \array_key_exists($name, $out)) {
                continue;
            }

            if (!$this->nullable[$name]) {
                throw new SchemaViolation(\sprintf('Required field "%s" is missing.', $name));
            }

            $out[$name] = null;
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $native coerced values
     * @return array<string,string|int|float|bool|null>
     */
    public function bind(array $native): array
    {
        $out = [];

        foreach ($native as $name => $value) {
            $out[$name] = $this->columns[$name]->bind($value);
        }

        return $out;
    }

    private static function assertIdent(string $name, string $what): void
    {
        if (preg_match(self::IDENT, $name) !== 1) {
            throw new \InvalidArgumentException(\sprintf(
                'A %s name must match %s; "%s" does not. Identifiers are interpolated into SQL, so '
                . 'anything outside that set is refused instead of escaped.',
                $what,
                self::IDENT,
                $name,
            ));
        }
    }
}
