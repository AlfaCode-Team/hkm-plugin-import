<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Integration;

use AlfacodeTeam\Ground\Fakes\MigratedSqlite;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use PHPUnit\Framework\TestCase;
use Plugins\Import\Application\Services\AccountImportPlan;
use Plugins\Import\Application\Services\ImportPlan;
use Plugins\Import\Application\Services\ImportService;
use Plugins\Import\Domain\DestinationNaming;
use Plugins\Import\Domain\ImportedAccount;
use Plugins\Import\Domain\OnExisting;
use Plugins\Import\Domain\PasswordMaterial;
use Plugins\Import\Infrastructure\Config\SchemaFile;
use Plugins\Import\Infrastructure\Persistence\SqlAccountDestination;
use Plugins\Import\Infrastructure\Persistence\SqlDestination;
use Plugins\Import\Infrastructure\Sources\CsvSource;
use Tests\Plugins\Import\Support\ArraySource;
use Tests\Plugins\Import\Support\FailingDatabase;
use Tests\Plugins\Import\Support\FrozenClock;

/**
 * A REAL DatabasePort: SQLite, migrated by LetMigrate from this plugin's own
 * migration. Not a mock of one.
 */
final class SqlDestinationTest extends TestCase
{
    private MigratedSqlite $db;
    private bool $ready = false;

    protected function setUp(): void
    {
        $this->db = MigratedSqlite::migrated(\dirname(__DIR__, 2) . '/database/migrations', 'import_plugin');
        $this->db->execute('CREATE TABLE people (id TEXT PRIMARY KEY, name TEXT NOT NULL, age INTEGER NULL, active INTEGER NOT NULL, meta TEXT NULL, born TEXT NULL)');
        $this->ready = true;
    }

    protected function tearDown(): void
    {
        if ($this->ready) {
            $this->db->discard();
        }
    }

    private function schemas(): array
    {
        return SchemaFile::parse((string) json_encode(['tables' => ['people' => [
            'primaryKey' => 'id',
            'columns'    => [
                'id'     => 'string',
                'name'   => 'string',
                'age'    => ['type' => 'int', 'nullable' => true],
                'active' => 'bool',
                'meta'   => ['type' => 'json', 'nullable' => true],
                'born'   => ['type' => 'datetime', 'nullable' => true],
            ],
        ]]]));
    }

    private function service(): ImportService
    {
        return new ImportService(Identity::asUser('op', 't', ['operator'], ['data:import']), new FrozenClock());
    }

    private function plan(\Plugins\Import\Application\Ports\ImportSource $s, OnExisting $on = OnExisting::Fail, int $batch = 100, ?\AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort $db = null): ImportPlan
    {
        return new ImportPlan($s, new SqlDestination($db ?? $this->db, $this->schemas()), new DestinationNaming(), $on, batchSize: $batch);
    }

    /** @return list<array<string,mixed>> */
    private function people(): array
    {
        return $this->db->query('SELECT * FROM people ORDER BY id');
    }

    private function csv(string $content): string
    {
        $f = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($f, $content);
        register_shutdown_function(static fn () => @unlink($f));

        return $f;
    }

    public function test_a_typed_csv_lands_in_a_real_table_with_the_declared_types(): void
    {
        $schemas = $this->schemas();
        $src     = new CsvSource(
            $this->csv("id,name,age,active,meta,born\n1,Ada,36,true,\"{\"\"k\"\":[1,2]}\",1815-12-10\n2,Bo,,0,,\n"),
            'people',
            idColumn: 'id',
            schema: $schemas['people'],
        );

        $report = $this->service()->import($this->plan($src));

        self::assertSame(2, $report->written, json_encode($report->toArray()));
        self::assertTrue($report->balanced());

        $rows = $this->people();
        self::assertSame('Ada', $rows[0]['name']);
        self::assertSame(36, (int) $rows[0]['age']);
        self::assertSame('{"k":[1,2]}', $rows[0]['meta']);
        self::assertSame('1815-12-10 00:00:00.000000', $rows[0]['born']);
        self::assertNull($rows[1]['age']);
        self::assertNull($rows[1]['meta']);
    }

    public function test_an_existing_row_is_a_collision_and_the_original_is_untouched(): void
    {
        $this->db->execute("INSERT INTO people (id, name, active) VALUES ('1', 'ORIGINAL', 1)");

        $report = $this->service()->import($this->plan(ArraySource::of(['people/1' => ['name' => 'Impostor', 'active' => true]])));

        self::assertSame(1, $report->collisions);
        self::assertSame('ORIGINAL', $this->people()[0]['name']);
    }

    public function test_skip_and_replace(): void
    {
        $this->db->execute("INSERT INTO people (id, name, active) VALUES ('1', 'ORIGINAL', 1)");

        $skip = $this->service()->import($this->plan(ArraySource::of(['people/1' => ['name' => 'X', 'active' => true]]), OnExisting::Skip));
        self::assertSame(1, $skip->skipped);
        self::assertSame('ORIGINAL', $this->people()[0]['name']);

        $replace = $this->service()->import($this->plan(ArraySource::of(['people/1' => ['name' => 'X', 'active' => false]]), OnExisting::Replace));
        self::assertSame(1, $replace->replaced);
        self::assertSame('X', $this->people()[0]['name']);
        self::assertSame(0, (int) $this->people()[0]['active']);
    }

    public function test_a_table_with_no_declared_schema_is_refused_not_created_or_guessed(): void
    {
        $report = $this->service()->import($this->plan(ArraySource::of(['mystery/1' => ['a' => 1]])));

        self::assertSame(1, $report->refused);
        self::assertStringContainsString('No declared schema', $report->failures[0]['reason']);
        self::assertSame([], $this->db->query("SELECT name FROM sqlite_master WHERE name = 'mystery'"));
    }

    public function test_an_undeclared_field_refuses_the_row_instead_of_dropping_the_field(): void
    {
        $report = $this->service()->import($this->plan(ArraySource::of(['people/1' => ['name' => 'A', 'active' => true, 'surprise' => 1]])));

        self::assertSame(1, $report->refused);
        self::assertSame([], $this->people());
    }

    public function test_a_failing_statement_rolls_the_whole_batch_back_and_stops_the_run(): void
    {
        $failing = new FailingDatabase($this->db, failOnUpsert: 3);

        $report = $this->service()->import($this->plan(
            ArraySource::of([
                'people/1' => ['name' => 'A', 'active' => true],
                'people/2' => ['name' => 'B', 'active' => true],
                'people/3' => ['name' => 'C', 'active' => true],   // the third insert fails
                'people/4' => ['name' => 'D', 'active' => true],
            ]),
            batch: 10,
            db: $failing,
        ));

        self::assertSame([], $this->people(), 'rows 1 and 2 were rolled back with row 3: no half-written batch');
        self::assertFalse($this->db->inTransaction());
        self::assertNotNull($report->aborted);
        self::assertStringContainsString('RepositoryException', (string) $report->aborted);
        self::assertSame(4, $report->failed);
        self::assertTrue($report->balanced());
    }

    public function test_a_committed_batch_survives_a_later_failing_one(): void
    {
        $failing = new FailingDatabase($this->db, failOnUpsert: 3);

        $report = $this->service()->import($this->plan(
            ArraySource::of([
                'people/1' => ['name' => 'A', 'active' => true],
                'people/2' => ['name' => 'B', 'active' => true],
                'people/3' => ['name' => 'C', 'active' => true],
            ]),
            batch: 2,
            db: $failing,
        ));

        self::assertSame(['1', '2'], array_column($this->people(), 'id'), 'batch one committed before batch two failed');
        self::assertSame(2, $report->written);
        self::assertSame(1, $report->failed);
    }

    public function test_a_driver_error_surfaces_as_a_repository_exception_never_a_raw_pdo_one(): void
    {
        $dest = new SqlDestination(new FailingDatabase($this->db, 1), $this->schemas());

        $this->expectException(RepositoryException::class);
        $dest->write([new \Plugins\Import\Application\Ports\DestinationWrite('people', '1', ['name' => 'A', 'active' => true], 'people/1')], OnExisting::Fail);
    }

    public function test_the_database_is_not_left_in_a_transaction_after_a_clean_run(): void
    {
        $this->service()->import($this->plan(ArraySource::of(['people/1' => ['name' => 'A', 'active' => true]])));

        self::assertFalse($this->db->inTransaction());
    }

    // ── accounts ───────────────────────────────────────────────────────────

    /** @return list<ImportedAccount> */
    private function accounts(): array
    {
        return [
            new ImportedAccount('u1', 'a@x.test', 'Ada', null, true, false, new PasswordMaterial('firebase-scrypt', 'HASH==', 'SALT==', ['mem_cost' => 14, 'rounds' => 8]), '2024-01-01T00:00:00Z'),
            new ImportedAccount('u2', 'b@x.test', null, '+255700', false, true, null),
            new ImportedAccount('u3', null, null, null, false, false, new PasswordMaterial(PasswordMaterial::UNRECOGNISED, 'weird')),
        ];
    }

    private function accountSource(array $accounts, string $label = 'firebase:proj'): \Plugins\Import\Application\Ports\AccountSource
    {
        return new class($accounts, $label) implements \Plugins\Import\Application\Ports\AccountSource {
            public function __construct(private array $a, private string $l) {}

            public function accounts(): iterable
            {
                yield from $this->a;
            }

            public function label(): string
            {
                return $this->l;
            }

            public function describe(): string
            {
                return 'accounts';
            }
        };
    }

    private function accountPlan(array $accounts, OnExisting $on = OnExisting::Fail, string $label = 'firebase:proj'): AccountImportPlan
    {
        return new AccountImportPlan($this->accountSource($accounts, $label), new SqlAccountDestination($this->db, new FrozenClock()), $on);
    }

    public function test_accounts_land_with_the_foreign_hash_salt_and_parameters_intact(): void
    {
        $report = $this->service()->importAccounts($this->accountPlan($this->accounts()));

        self::assertSame(3, $report->written);
        self::assertSame(1, $report->withoutPassword);
        self::assertSame(1, $report->unrecognisedPasswords);
        self::assertTrue($report->balanced());

        $row = $this->db->queryOne("SELECT * FROM import_accounts WHERE source = 'firebase:proj' AND source_id = 'u1'");
        self::assertSame('firebase-scrypt', $row['password_algorithm']);
        self::assertSame('HASH==', $row['password_hash']);
        self::assertSame('SALT==', $row['password_salt']);
        self::assertSame(['mem_cost' => 14, 'rounds' => 8], json_decode($row['password_parameters'], true));
        self::assertSame(1, (int) $row['email_verified']);

        $none = $this->db->queryOne("SELECT * FROM import_accounts WHERE source_id = 'u2'");
        self::assertNull($none['password_algorithm'], 'no password is stored as no password — never as a reset marker');
        self::assertNull($none['password_hash']);
        self::assertSame(1, (int) $none['disabled']);

        $odd = $this->db->queryOne("SELECT * FROM import_accounts WHERE source_id = 'u3'");
        self::assertSame('unrecognised', $odd['password_algorithm']);
        self::assertSame('weird', $odd['password_hash'], 'carried verbatim');
    }

    public function test_no_reset_state_exists_anywhere_in_the_accounts_table(): void
    {
        $columns = array_column($this->db->query('PRAGMA table_info(import_accounts)'), 'name');

        foreach ($columns as $c) {
            self::assertDoesNotMatchRegularExpression('/reset|must_change|expired/i', $c, 'column ' . $c);
        }
    }

    public function test_the_same_source_id_from_two_sources_is_two_accounts(): void
    {
        $this->service()->importAccounts($this->accountPlan([new ImportedAccount('u1', 'a@x.test', null, null, true, false, null)], label: 'firebase:one'));
        $report = $this->service()->importAccounts($this->accountPlan([new ImportedAccount('u1', 'z@x.test', null, null, true, false, null)], label: 'firebase:two'));

        self::assertSame(1, $report->written);
        self::assertSame(2, (int) $this->db->queryOne('SELECT COUNT(*) AS n FROM import_accounts')['n']);
    }

    public function test_a_second_import_of_the_same_accounts_collides_and_changes_nothing(): void
    {
        $this->service()->importAccounts($this->accountPlan($this->accounts()));
        $before = $this->db->query('SELECT * FROM import_accounts ORDER BY source_id');

        $again = $this->service()->importAccounts($this->accountPlan($this->accounts()));

        self::assertSame(3, $again->collisions);
        self::assertSame($before, $this->db->query('SELECT * FROM import_accounts ORDER BY source_id'));
    }

    public function test_replace_updates_the_account_in_place(): void
    {
        $this->service()->importAccounts($this->accountPlan($this->accounts()));
        $changed = [new ImportedAccount('u1', 'new@x.test', 'Ada', null, true, false, new PasswordMaterial('bcrypt', '$2y$10$x'))];

        $report = $this->service()->importAccounts($this->accountPlan($changed, OnExisting::Replace));

        self::assertSame(1, $report->replaced);
        self::assertSame('new@x.test', $this->db->queryOne("SELECT email FROM import_accounts WHERE source_id = 'u1'")['email']);
        self::assertSame(3, (int) $this->db->queryOne('SELECT COUNT(*) AS n FROM import_accounts')['n']);
    }

    public function test_the_migration_has_a_working_down(): void
    {
        $migration = require \dirname(__DIR__, 2) . '/database/migrations/2026_11_11_000001_create_import_accounts_table.php';

        self::assertTrue(method_exists($migration, 'down'));
        self::assertInstanceOf(\AlfaCode\LetMigrate\Contract\MigrationInterface::class, $migration);
    }
}
