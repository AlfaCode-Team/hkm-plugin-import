<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Unit;

use AlfacodeTeam\Ground\Fakes\MigratedSqlite;
use AlfacodeTeam\PhpIoCli\AbstractCommand;
use AlfacodeTeam\PhpIoCli\BufferIO;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DocumentStorePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientPort;
use PHPUnit\Framework\TestCase;
use Plugins\Import\Infrastructure\Cli\ImportRunCommand;
use Plugins\Import\Infrastructure\Cli\ImportStatusCommand;
use Plugins\Import\Infrastructure\Config\ImportConfig;
use Plugins\Import\Infrastructure\Support\ImportEnvironment;
use Plugins\Import\Infrastructure\Support\Messages;
use Tests\Plugins\Import\Support\FakeFirestore;
use Tests\Plugins\Import\Support\FakeHttpClient;
use Tests\Plugins\Import\Support\FrozenClock;
use Tests\Plugins\Import\Support\InMemoryDocumentStore;

/**
 * The commands, actually EXECUTED through php-io-cli's AbstractCommand::execute
 * with a BufferIO — option parsing, the assembler, the service and the real
 * Firestore REST client (over a fake HTTP transport) all in one path.
 */
final class CommandTest extends TestCase
{
    private InMemoryDocumentStore $store;
    private ?MigratedSqlite $db = null;
    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        $this->store = new InMemoryDocumentStore();
    }

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @unlink($f);
        }

        $this->db?->discard();
    }

    private function file(string $content): string
    {
        $f = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($f, $content);
        $this->tmp[] = $f;

        return $f;
    }

    private function env(?ImportConfig $config = null, ?HttpClientPort $http = null): ImportEnvironment
    {
        return new ImportEnvironment(
            $config ?? new ImportConfig(),
            fn (string $port): ?object => match ($port) {
                DocumentStorePort::class => $this->store,
                DatabasePort::class      => $this->database(),
                HttpClientPort::class    => $http,
                default                  => null,
            },
            new FrozenClock(),
        );
    }

    private function database(): MigratedSqlite
    {
        return $this->db ??= MigratedSqlite::migrated(\dirname(__DIR__, 2) . '/database/migrations', 'import_cmd');
    }

    /** @return array{code:int, output:string} */
    private function runCommand(AbstractCommand $command, array $tokens): array
    {
        $io = new BufferIO();

        ob_start();
        $code   = $command->execute($tokens, $io);
        $direct = (string) ob_get_clean();

        return ['code' => $code, 'output' => (string) preg_replace('/\e\[[0-9;]*m/', '', $direct . "\n" . $io->getOutput())];
    }

    /** @return array{code:int, output:string} */
    private function runImport(array $tokens, ?ImportEnvironment $env = null): array
    {
        return $this->runCommand(new ImportRunCommand($env ?? $this->env(), new Messages()), $tokens);
    }

    public function test_a_csv_is_imported_into_documents_and_the_report_is_printed(): void
    {
        $csv = $this->file("id,name\n1,Ada\n2,Bo\n");

        $r = $this->runImport(['csv', '--to=documents', "--file={$csv}", '--collection=people', '--id-column=id', '--untyped']);

        self::assertSame(AbstractCommand::SUCCESS, $r['code'], $r['output']);
        self::assertSame(['name' => 'Ada'], $this->store->data['people']['1']);
        self::assertStringContainsString('Import report', $r['output']);
        self::assertStringContainsString('Written', $r['output']);
        self::assertStringContainsString('Every record accounted for', $r['output']);
        self::assertStringContainsString('Import finished with no failures', $r['output']);
    }

    public function test_the_csv_without_schema_or_untyped_is_refused_with_the_reason(): void
    {
        $csv = $this->file("id,n\n1,2\n");

        $r = $this->runImport(['csv', '--to=documents', "--file={$csv}", '--collection=p', '--id-column=id']);

        self::assertSame(AbstractCommand::FAILURE, $r['code']);
        self::assertStringContainsString('will not guess types', $r['output']);
        self::assertSame([], $this->store->data);
    }

    public function test_a_dry_run_prints_the_banner_and_writes_nothing(): void
    {
        $r = $this->runImport(['json', '--to=documents', '--file=' . $this->file('[{"id":"a","v":1}]'), '--collection=t', '--dry-run']);

        self::assertSame(AbstractCommand::SUCCESS, $r['code'], $r['output']);
        self::assertStringContainsString('DRY RUN', $r['output']);
        self::assertSame([], $this->store->log);
    }

    public function test_the_json_flag_prints_the_machine_readable_report_only(): void
    {
        $r = $this->runImport(['json', '--to=documents', '--file=' . $this->file('[{"id":"a","v":1}]'), '--collection=t', '--json']);

        $decoded = json_decode(substr($r['output'], (int) strpos($r['output'], '{')), true);

        self::assertSame(1, $decoded['written']);
        self::assertTrue($decoded['balanced']);
        self::assertStringNotContainsString('Importing from', $r['output']);
    }

    public function test_a_failed_record_makes_the_exit_code_non_zero_and_is_named(): void
    {
        $r = $this->runImport(['json', '--to=documents', '--file=' . $this->file('[{"id":"a","v":1},{"v":2}]'), '--collection=t']);

        self::assertSame(AbstractCommand::FAILURE, $r['code']);
        self::assertStringContainsString('First failures', $r['output']);
        self::assertStringContainsString('has no usable "id"', $r['output']);
        self::assertStringContainsString('1 failed record', $r['output']);
        self::assertSame(['v' => 1], $this->store->data['t']['a'], 'the good record was still imported');
    }

    public function test_unknown_source_and_missing_destination_are_usage_errors(): void
    {
        $r1 = $this->runImport(['oracle', '--to=documents']);
        self::assertSame(AbstractCommand::INVALID, $r1['code']);
        self::assertStringContainsString('Unknown source "oracle"', $r1['output']);

        $r2 = $this->runImport(['csv']);
        self::assertSame(AbstractCommand::INVALID, $r2['code']);
        self::assertStringContainsString('--to=documents', $r2['output']);
    }

    public function test_a_bad_enum_option_lists_the_allowed_values(): void
    {
        $r = $this->runImport(['csv', '--to=documents', '--on-existing=overwrite']);

        self::assertSame(AbstractCommand::INVALID, $r['code']);
        self::assertStringContainsString('fail, skip, replace', $r['output']);
    }

    public function test_the_csv_goes_into_sql_through_a_declared_schema(): void
    {
        $this->database()->execute('CREATE TABLE people (id TEXT PRIMARY KEY, name TEXT NOT NULL, age INTEGER NULL)');
        $schema = $this->file(json_encode(['tables' => ['people' => ['primaryKey' => 'id', 'columns' => ['id' => 'string', 'name' => 'string', 'age' => ['type' => 'int', 'nullable' => true]]]]]));
        $csv    = $this->file("id,name,age\n1,Ada,36\n2,Bo,\n");

        $r = $this->runImport(['csv', '--to=sql', "--file={$csv}", '--collection=people', '--id-column=id', "--schema={$schema}"]);

        self::assertSame(AbstractCommand::SUCCESS, $r['code'], $r['output']);
        self::assertSame(36, (int) $this->database()->queryOne("SELECT age FROM people WHERE id = '1'")['age']);
        self::assertNull($this->database()->queryOne("SELECT age FROM people WHERE id = '2'")['age']);
    }

    public function test_writing_to_sql_without_a_schema_is_refused(): void
    {
        $r = $this->runImport(['json', '--to=sql', '--file=' . $this->file('[{"id":"a"}]'), '--collection=t']);

        self::assertSame(AbstractCommand::FAILURE, $r['code']);
        self::assertStringContainsString('--schema', $r['output']);
    }

    public function test_a_second_run_reports_collisions_and_exits_non_zero(): void
    {
        $args = ['json', '--to=documents', '--file=' . $this->file('[{"id":"a","v":1}]'), '--collection=t'];

        self::assertSame(AbstractCommand::SUCCESS, $this->runImport($args)['code']);
        $second = $this->runImport($args);

        self::assertSame(AbstractCommand::FAILURE, $second['code']);
        self::assertStringContainsString('Collisions', $second['output']);

        $resume = $this->runImport([...$args, '--on-existing=skip']);
        self::assertSame(AbstractCommand::SUCCESS, $resume['code']);
    }

    // ── Firestore, end to end over a fake transport ────────────────────────

    /** An HTTP transport that answers like Firestore's REST API, from a FakeFirestore tree. */
    private function firestoreOverHttp(FakeFirestore $tree): FakeHttpClient
    {
        return new FakeHttpClient(static function (string $method, string $url, array $o) use ($tree) {
            $path = (string) preg_replace('#^https://firestore\.googleapis\.com/v1/projects/test/databases/\(default\)/documents/?#', '', rawurldecode($url));

            if ($method === 'POST' && str_ends_with($path, ':listCollectionIds')) {
                $parent = rtrim(substr($path, 0, -strlen(':listCollectionIds')), '/');
                $page   = $tree->listCollectionIds($parent, $o['json']['pageToken'] ?? null);

                return FakeHttpClient::json(['collectionIds' => $page['ids']] + ($page['nextPageToken'] === null ? [] : ['nextPageToken' => $page['nextPageToken']]));
            }

            $page = $tree->listDocuments($path, $o['query']['pageToken'] ?? null);

            return FakeHttpClient::json(['documents' => $page['documents']] + ($page['nextPageToken'] === null ? [] : ['nextPageToken' => $page['nextPageToken']]));
        });
    }

    public function test_firestore_end_to_end_through_the_command_the_rest_client_and_a_document_store(): void
    {
        $tree = new FakeFirestore([
            'users/u1'             => ['name' => 'Ada'],
            'users/u1/orders/o1'   => ['total' => 10],
            'users/u2/orders/o1'   => ['total' => 5],     // users/u2 has NO document
            'users/empty'          => [],
        ], [1, 2]);

        $http = $this->firestoreOverHttp($tree);
        $env  = $this->env(new ImportConfig(firestoreProject: 'test', firestoreAccessToken: 'TOK-SECRET', batchSize: 2), $http);

        $r = $this->runImport(['firestore', '--to=documents'], $env);

        self::assertSame(AbstractCommand::SUCCESS, $r['code'], $r['output']);
        self::assertSame(['name' => 'Ada'], $this->store->data['users']['u1']);
        self::assertSame([], $this->store->data['users']['empty']);
        self::assertSame(['total' => 10], $this->store->data['users__orders']['u1:o1']);
        self::assertSame(['total' => 5], $this->store->data['users__orders']['u2:o1']);
        self::assertArrayNotHasKey('u2', $this->store->data['users']);
        self::assertStringContainsString('Parent paths with no document', $r['output']);

        foreach ($http->requests as $req) {
            self::assertSame('Bearer TOK-SECRET', $req['options']['headers']['Authorization']);
            self::assertStringNotContainsString('TOK-SECRET', $req['url']);
        }

        self::assertStringNotContainsString('TOK-SECRET', $r['output']);
    }

    public function test_firestore_without_any_credential_says_which_variables_to_set_and_prints_no_secret(): void
    {
        $env = $this->env(new ImportConfig(firestoreProject: 'test'), new FakeHttpClient(fn () => FakeHttpClient::json([])));

        $r = $this->runImport(['firestore', '--to=documents'], $env);

        self::assertSame(AbstractCommand::FAILURE, $r['code']);
        self::assertStringContainsString('IMPORT_FIRESTORE_CREDENTIALS', $r['output']);
    }

    public function test_a_missing_http_client_is_named_in_the_error(): void
    {
        $r = $this->runImport(['firestore', '--to=documents'], $this->env(new ImportConfig(firestoreProject: 'test', firestoreAccessToken: 't'), null));

        self::assertSame(AbstractCommand::FAILURE, $r['code']);
        self::assertStringContainsString('http.client', $r['output']);
    }

    // ── status: the command somebody pastes into a ticket ──────────────────

    public function test_status_says_configured_or_not_and_never_prints_a_value(): void
    {
        $config = new ImportConfig(
            firestoreProject: 'proj-visible-id',
            firestoreCredentials: '{"private_key":"-----BEGIN PRIVATE KEY-----SECRETKEY"}',
            firestoreAccessToken: 'ACCESS-TOKEN-SECRET',
            supabaseDsn: 'pgsql:host=db.example.supabase.co;dbname=postgres',
            supabaseUser: 'postgres',
            supabasePassword: 'DB-PASSWORD-SECRET',
        );

        $r = $this->runCommand(new ImportStatusCommand($this->env($config), new Messages(), static fn (string $p): bool => $p === DocumentStorePort::class), []);

        self::assertSame(AbstractCommand::SUCCESS, $r['code']);
        self::assertStringContainsString('configured', $r['output']);

        foreach (['SECRETKEY', 'ACCESS-TOKEN-SECRET', 'DB-PASSWORD-SECRET', 'db.example.supabase.co', 'postgres'] as $secret) {
            self::assertStringNotContainsString($secret, $r['output']);
        }
    }

    public function test_the_config_object_never_dumps_a_credential(): void
    {
        $config = new ImportConfig(firestoreCredentials: 'CRED-SECRET', firestoreAccessToken: 'TOK-SECRET', supabasePassword: 'PW-SECRET');

        ob_start();
        var_dump($config);
        $dump = (string) ob_get_clean() . $config->describe();

        foreach (['CRED-SECRET', 'TOK-SECRET', 'PW-SECRET'] as $s) {
            self::assertStringNotContainsString($s, $dump);
        }
    }

    public function test_no_command_option_carries_a_credential(): void
    {
        $command = new ImportRunCommand($this->env(), new Messages());
        $help    = $this->runCommand($command, ['--help']);

        foreach (['token', 'password', 'secret', 'credential', 'dsn'] as $word) {
            self::assertDoesNotMatchRegularExpression('/--[a-z-]*' . $word . '/i', $help['output'], "an option mentioning {$word}");
        }
    }
}
