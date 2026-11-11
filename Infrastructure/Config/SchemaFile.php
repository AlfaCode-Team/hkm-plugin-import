<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Config;

use Plugins\Import\Domain\TableSchema;

/**
 * Reads the DECLARED schema an operator wrote.
 *
 *     { "tables": {
 *         "users": { "primaryKey": "id",
 *                    "columns": { "id": "string",
 *                                 "age": { "type": "int", "nullable": true },
 *                                 "profile": "json" } } } }
 *
 * Types: string, int, float, bool, json, datetime, decimal. A column is
 * NOT NULL unless it says `"nullable": true`.
 */
final class SchemaFile
{
    private function __construct() {}

    /** @return array<string,TableSchema> */
    public static function load(string $path): array
    {
        $raw = @file_get_contents($path);

        if ($raw === false) {
            throw new \InvalidArgumentException('Cannot read the schema file: ' . basename($path));
        }

        return self::parse($raw);
    }

    /** @return array<string,TableSchema> */
    public static function parse(string $json): array
    {
        try {
            $data = json_decode($json, true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('The schema file is not valid JSON: ' . $e->getMessage());
        }

        $tables = \is_array($data) ? ($data['tables'] ?? null) : null;

        if (!\is_array($tables) || $tables === []) {
            throw new \InvalidArgumentException('The schema file must have a non-empty "tables" object.');
        }

        $out = [];

        foreach ($tables as $name => $spec) {
            if (!\is_array($spec)) {
                throw new \InvalidArgumentException("Table \"{$name}\" must be an object.");
            }

            $out[(string) $name] = TableSchema::fromArray((string) $name, $spec);
        }

        return $out;
    }
}
