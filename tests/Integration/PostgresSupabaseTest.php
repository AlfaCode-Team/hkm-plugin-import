<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException;
use PHPUnit\Framework\TestCase;
use Plugins\Import\Infrastructure\Gateways\PdoSupabaseReader;
use Plugins\Import\Infrastructure\Sources\SupabaseAuthSource;
use Plugins\Import\Infrastructure\Sources\SupabaseSource;
use Tests\Plugins\Import\Support\FrozenClock;

/**
 * The PDO reader against a REAL PostgreSQL — the one piece of the Supabase
 * path that can be exercised without a Supabase project, because Supabase's
 * database IS Postgres and the reader only speaks SQL and information_schema.
 *
 * OPT-IN: it needs IMPORT_TEST_PGSQL_DSN (+ _USER, _PASSWORD) pointing at a
 * THROWAWAY database, because it creates an `auth` schema and a `public` table.
 * It refuses to run if `auth.users` already exists, and it drops only what it
 * created itself. Never point it at a real Supabase project.
 *
 *   IMPORT_TEST_PGSQL_DSN='pgsql:host=127.0.0.1;port=54399;dbname=import_scratch' \
 *   IMPORT_TEST_PGSQL_USER=importtest  phpunit --testsuite Integration
 */
final class PostgresSupabaseTest extends TestCase
{
    private ?\PDO $pdo = null;
    private bool $createdAuth = false;
    private bool $ready = false;

    /** @var list<string> */
    private array $sql = [];

    protected function setUp(): void
    {
        $dsn = getenv('IMPORT_TEST_PGSQL_DSN') ?: '';

        if ($dsn === '' || !\in_array('pgsql', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Set IMPORT_TEST_PGSQL_DSN (a THROWAWAY Postgres) to run the Supabase reader against a real database.');
        }

        $this->pdo = new \PDO($dsn, getenv('IMPORT_TEST_PGSQL_USER') ?: null, getenv('IMPORT_TEST_PGSQL_PASSWORD') ?: null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);

        if ($this->pdo->query("SELECT to_regclass('auth.users')")->fetchColumn() !== null) {
            self::markTestSkipped('auth.users already exists here: this is not a throwaway database. Refusing to touch it.');
        }

        $this->pdo->exec('CREATE SCHEMA auth');
        $this->createdAuth = true;
        $this->ready       = true;

        $this->pdo->exec(<<<'SQL'
            CREATE TABLE auth.users (
                id uuid PRIMARY KEY, email text, phone text, encrypted_password text,
                email_confirmed_at timestamptz, raw_user_meta_data jsonb, banned_until timestamptz,
                deleted_at timestamptz, created_at timestamptz
            )
        SQL);

        $this->pdo->exec(<<<'SQL'
            CREATE TABLE public.import_test_items (
                id integer PRIMARY KEY, title text NOT NULL, price numeric(10,2) NOT NULL, meta jsonb,
                ok boolean NOT NULL, at timestamptz, born date, tags text[], naive timestamp, blob bytea
            )
        SQL);

        $this->pdo->exec('CREATE TABLE public.import_test_composite (a int, b int, PRIMARY KEY (a, b))');

        for ($i = 1; $i <= 25; $i++) {
            $this->pdo->prepare('INSERT INTO public.import_test_items VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)')->execute([
                $i, "item {$i}", $i . '.50', json_encode(['n' => $i]), $i % 2 === 0 ? 'true' : 'false',
                '2024-01-02 03:04:05+03', '2024-01-0' . (1 + $i % 9), '{a,b}', '2024-01-02 03:04:05',
            ]);
        }

        $bcrypt = password_hash('pw', \PASSWORD_BCRYPT, ['cost' => 4]);
        $ins    = $this->pdo->prepare('INSERT INTO auth.users VALUES (?, ?, ?, ?, ?, ?, ?, ?, now())');
        $ins->execute(['00000000-0000-0000-0000-000000000001', 'a@x.test', null, $bcrypt, '2024-01-01', '{"full_name":"Ada"}', null, null]);
        $ins->execute(['00000000-0000-0000-0000-000000000002', 'b@x.test', '+255700', '', null, '{}', '2099-01-01', null]);
        $ins->execute(['00000000-0000-0000-0000-000000000003', 'c@x.test', null, null, null, null, null, '2024-02-02']);
    }

    protected function tearDown(): void
    {
        if (!$this->ready) {
            return;
        }

        $this->pdo->exec('DROP TABLE IF EXISTS public.import_test_items');
        $this->pdo->exec('DROP TABLE IF EXISTS public.import_test_composite');

        if ($this->createdAuth) {
            $this->pdo->exec('DROP TABLE IF EXISTS auth.users');
            $this->pdo->exec('DROP SCHEMA IF EXISTS auth');
        }
    }

    private function reader(): PdoSupabaseReader
    {
        $recording = new class(getenv('IMPORT_TEST_PGSQL_DSN'), getenv('IMPORT_TEST_PGSQL_USER') ?: null, getenv('IMPORT_TEST_PGSQL_PASSWORD') ?: null, $this->sql) extends \PDO {
            /** @param list<string> $log */
            public function __construct(string $dsn, ?string $u, ?string $p, private array &$log)
            {
                parent::__construct($dsn, $u, $p);
            }

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                $this->log[] = $query;

                return parent::prepare($query, $options);
            }
        };

        return new PdoSupabaseReader($recording, 'pg-test');
    }

    public function test_the_catalogue_is_read_not_inferred(): void
    {
        $reader  = $this->reader();
        $columns = array_column($reader->columns('public', 'import_test_items'), 'type', 'name');

        self::assertSame('integer', $columns['id']);
        self::assertSame('numeric', $columns['price']);
        self::assertSame('jsonb', $columns['meta']);
        self::assertSame('timestamp with time zone', $columns['at']);
        self::assertSame('ARRAY', $columns['tags']);
        self::assertSame(['id'], $reader->primaryKey('public', 'import_test_items'));
        self::assertSame(['a', 'b'], $reader->primaryKey('public', 'import_test_composite'));
        self::assertFalse(array_column($reader->columns('public', 'import_test_items'), 'nullable', 'name')['title']);
    }

    public function test_every_row_is_read_by_keyset_across_pages_and_no_sql_offsets(): void
    {
        $src  = new SupabaseSource($this->reader(), ['import_test_items'], pageSize: 7);
        $recs = iterator_to_array($src->records(), false);

        self::assertCount(25, $recs);
        self::assertSame(range(1, 25), array_map(static fn ($r): int => (int) $r->path->id(), $recs), 'in key order, none repeated, none missing');

        $paged = array_filter($this->sql, static fn (string $q): bool => str_contains($q, 'import_test_items'));
        self::assertNotEmpty($paged);

        foreach ($paged as $q) {
            self::assertStringNotContainsStringIgnoringCase('OFFSET', $q);
        }
    }

    public function test_real_postgres_values_are_coerced_to_their_catalogue_types(): void
    {
        $recs = iterator_to_array((new SupabaseSource($this->reader(), ['import_test_items'], pageSize: 100))->records(), false);
        $f    = $recs[1]->fields;   // id = 2

        self::assertSame('item 2', $f['title']);
        self::assertSame('2.50', $f['price'], 'numeric stays an exact decimal string');
        self::assertSame(['n' => 2], $f['meta']);
        self::assertTrue($f['ok']);
        self::assertSame('2024-01-02T00:04:05+00:00', $f['at']->format('c'), 'timestamptz normalised to UTC');
        self::assertInstanceOf(\DateTimeImmutable::class, $f['born']);
        self::assertSame('{a,b}', $f['tags'], 'an array column is carried raw, as the driver returned it');
        self::assertSame('2024-01-02 03:04:05', $f['naive'], 'timestamp WITHOUT a zone is not given one');
        self::assertNull($f['blob']);
    }

    public function test_a_composite_primary_key_is_refused(): void
    {
        $this->expectException(GatewayException::class);
        iterator_to_array((new SupabaseSource($this->reader(), ['import_test_composite']))->records());
    }

    public function test_a_hostile_identifier_never_reaches_sql(): void
    {
        $reader = $this->reader();

        foreach (['x"; DROP TABLE auth.users; --', 'a b', '', '1abc', str_repeat('a', 64)] as $bad) {
            try {
                $reader->columns('public', $bad);
                self::fail('expected a refusal for ' . var_export($bad, true));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }

        self::assertNotNull($this->pdo->query("SELECT to_regclass('auth.users')")->fetchColumn(), 'and the table is still there');
    }

    public function test_a_table_that_does_not_exist_is_an_error_not_an_empty_import(): void
    {
        $this->expectException(GatewayException::class);
        iterator_to_array((new SupabaseSource($this->reader(), ['import_test_nope']))->records());
    }

    public function test_auth_users_are_imported_with_the_real_bcrypt_hash(): void
    {
        $accounts = iterator_to_array((new SupabaseAuthSource($this->reader(), new FrozenClock(1_800_000_000), pageSize: 2))->accounts(), false);

        self::assertCount(3, $accounts);
        self::assertSame('bcrypt', $accounts[0]->password?->algorithm);
        self::assertTrue(password_verify('pw', (string) $accounts[0]->password?->hash));
        self::assertSame('Ada', $accounts[0]->displayName);
        self::assertTrue($accounts[0]->emailVerified);
        self::assertNull($accounts[1]->password, 'empty encrypted_password = no password');
        self::assertTrue($accounts[1]->disabled, 'banned until 2099');
        self::assertTrue($accounts[2]->disabled, 'soft-deleted');
    }

    public function test_the_identity_names_host_and_database_but_never_a_dsn_password(): void
    {
        $dsn    = (string) getenv('IMPORT_TEST_PGSQL_DSN') . ';password=DSN-EMBEDDED-SECRET';
        $reader = PdoSupabaseReader::connect($dsn, getenv('IMPORT_TEST_PGSQL_USER') ?: '', '');

        self::assertMatchesRegularExpression('#^[^/]+/[^/]+$#', $reader->identity());
        self::assertStringNotContainsString('DSN-EMBEDDED-SECRET', $reader->identity() . $reader->describe());
    }

    public function test_connect_errors_do_not_echo_the_password(): void
    {
        try {
            PdoSupabaseReader::connect('pgsql:host=127.0.0.1;port=1;dbname=x', 'u', 'SuperSecretPw!');
            self::fail('expected a connection failure');
        } catch (GatewayException $e) {
            self::assertStringNotContainsString('SuperSecretPw!', $e->getMessage());
        }
    }
}
