<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Gateways;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException;
use Plugins\Import\Application\Ports\SupabaseReader;

/**
 * Reads a Supabase project's Postgres directly (PDO pgsql).
 *
 * ════════════════════════════════════════════════════════════════════════════
 * WHY NOT THE REST API
 * ════════════════════════════════════════════════════════════════════════════
 *
 * Supabase's Auth admin API does not return `encrypted_password` at all — the
 * hash exists only in `auth.users`, reachable only with a database connection.
 * Appwrite's importer connects over PDO for the same reason. Reading through
 * PostgREST would also mean its row limits and its offset/Range paging.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * Every page is a KEYSET page
 * ────────────────────────────────────────────────────────────────────────────
 * `WHERE key > :after ORDER BY key LIMIT n`. No OFFSET, so page N costs the same
 * as page 1 and a row inserted behind the cursor cannot shift later pages.
 * Needs a primary key, which is why composite and missing keys are refused
 * upstream.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * Identifiers are validated, not escaped
 * ────────────────────────────────────────────────────────────────────────────
 * A schema, table or column name is interpolated into SQL (it cannot be a bound
 * parameter). Anything outside `[A-Za-z_][A-Za-z0-9_$]{0,62}` is refused
 * outright; the quoting that follows is then belt, not braces.
 */
final class PdoSupabaseReader implements SupabaseReader
{
    private const IDENT = '/^[A-Za-z_][A-Za-z0-9_$]{0,62}$/';

    public function __construct(
        private readonly \PDO $pdo,
        private readonly string $label = 'supabase',
        private readonly string $identity = 'supabase',
    )
    {
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    public static function connect(
        string $dsn,
        string $user,
        #[\SensitiveParameter] string $password,
    ): self {
        try {
            $pdo = new \PDO($dsn, $user, $password, [
                \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_TIMEOUT            => 10,
                \PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (\PDOException $e) {
            throw new GatewayException(
                'Could not connect to the Supabase database: ' . self::scrub($e->getMessage(), $password),
                layer: 'gateway.import.supabase.connect',
            );
        }

        // Only host and dbname are lifted out of the DSN, by name. The DSN as a
        // whole is never echoed: a pgsql DSN may carry `password=`.
        $part = static fn (string $key): string => preg_match('/(?:^|[;\s])' . $key . '=([^;\s]+)/', $dsn, $m) === 1 ? $m[1] : '?';
        $where = $part('host') . '/' . $part('dbname');

        return new self($pdo, 'supabase ' . $where, $where);
    }

    public function columns(string $schema, string $table): array
    {
        self::ident($schema);
        self::ident($table);

        $rows = $this->run(
            'SELECT column_name, data_type, is_nullable FROM information_schema.columns '
            . 'WHERE table_schema = :s AND table_name = :t ORDER BY ordinal_position',
            ['s' => $schema, 't' => $table],
        );

        $out = [];

        foreach ($rows as $row) {
            $out[] = [
                'name'     => (string) $row['column_name'],
                'type'     => (string) $row['data_type'],
                'nullable' => $row['is_nullable'] === 'YES',
            ];
        }

        return $out;
    }

    public function primaryKey(string $schema, string $table): array
    {
        self::ident($schema);
        self::ident($table);

        $rows = $this->run(
            'SELECT kcu.column_name FROM information_schema.table_constraints tc '
            . 'JOIN information_schema.key_column_usage kcu '
            . 'ON tc.constraint_name = kcu.constraint_name AND tc.table_schema = kcu.table_schema '
            . 'AND tc.table_name = kcu.table_name '
            . "WHERE tc.constraint_type = 'PRIMARY KEY' AND tc.table_schema = :s AND tc.table_name = :t "
            . 'ORDER BY kcu.ordinal_position',
            ['s' => $schema, 't' => $table],
        );

        return array_values(array_map(static fn (array $r): string => (string) $r['column_name'], $rows));
    }

    public function after(string $schema, string $table, string $keyColumn, ?string $after, int $limit): array
    {
        self::ident($schema);
        self::ident($table);
        self::ident($keyColumn);

        if ($limit < 1) {
            throw new \InvalidArgumentException('A page limit must be at least 1.');
        }

        $key = '"' . $keyColumn . '"';
        $sql = 'SELECT * FROM "' . $schema . '"."' . $table . '"'
            . ($after === null ? '' : ' WHERE ' . $key . ' > :after')
            . ' ORDER BY ' . $key . ' ASC LIMIT ' . $limit;

        return $this->run($sql, $after === null ? [] : ['after' => $after]);
    }

    public function identity(): string
    {
        return $this->identity;
    }

    public function describe(): string
    {
        return $this->label;
    }

    /**
     * @param array<string,scalar> $params
     * @return list<array<string,mixed>>
     */
    private function run(string $sql, array $params): array
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            return array_values($stmt->fetchAll(\PDO::FETCH_ASSOC));
        } catch (\PDOException $e) {
            throw new GatewayException(
                'Supabase query failed (SQLSTATE ' . (string) $e->getCode() . ').',
                layer: 'gateway.import.supabase.query',
                previous: $e,
            );
        }
    }

    private static function ident(string $name): void
    {
        if (preg_match(self::IDENT, $name) !== 1) {
            throw new \InvalidArgumentException(\sprintf(
                'Identifier "%s" is refused: only [A-Za-z_][A-Za-z0-9_$]{0,62} may be used as a schema, table or column name.',
                preg_replace('/[^\x20-\x7E]/', '?', $name),
            ));
        }
    }

    private static function scrub(string $message, string $password): string
    {
        $message = $password === '' ? $message : str_replace($password, '[redacted]', $message);

        return substr($message, 0, 300);
    }
}
