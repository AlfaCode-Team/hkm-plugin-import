<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Unit;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use PHPUnit\Framework\TestCase;
use Plugins\Import\Application\Ports\ImportDestination;
use Plugins\Import\Application\Services\ImportPlan;
use Plugins\Import\Application\Services\ImportReport;
use Plugins\Import\Application\Services\ImportService;
use Plugins\Import\Domain\DestinationNaming;
use Plugins\Import\Domain\IdPolicy;
use Plugins\Import\Domain\ImportRecord;
use Plugins\Import\Domain\OnExisting;
use Plugins\Import\Domain\ReservedFieldPolicy;
use Plugins\Import\Domain\SourcePath;
use Plugins\Import\Infrastructure\Persistence\DocumentStoreDestination;
use Plugins\Import\Infrastructure\Sources\FirestoreSource;
use Tests\Plugins\Import\Support\ArraySource;
use Tests\Plugins\Import\Support\FakeFirestore;
use Tests\Plugins\Import\Support\FrozenClock;
use Tests\Plugins\Import\Support\InMemoryDocumentStore;
use Tests\Plugins\Import\Support\NeverIterated;

final class ImportServiceTest extends TestCase
{
    private InMemoryDocumentStore $store;

    protected function setUp(): void
    {
        $this->store = new InMemoryDocumentStore();
    }

    private function service(?Identity $who = null): ImportService
    {
        return new ImportService($who ?? $this->operator(), new FrozenClock());
    }

    private function operator(): Identity
    {
        return Identity::asUser('op', 't', ['operator'], ['data:import']);
    }

    private function plan(\Plugins\Import\Application\Ports\ImportSource $source, array $o = []): ImportPlan
    {
        return new ImportPlan(
            source:                    $source,
            destination:               $o['destination'] ?? new DocumentStoreDestination($this->store),
            naming:                    $o['naming'] ?? new DestinationNaming(),
            onExisting:                $o['onExisting'] ?? OnExisting::Fail,
            reservedFields:            $o['reserved'] ?? ReservedFieldPolicy::Refuse,
            materializeMissingParents: $o['materialize'] ?? false,
            dryRun:                    $o['dry'] ?? false,
            maxFailures:               $o['maxFailures'] ?? 0,
            batchSize:                 $o['batch'] ?? 3,
            ledgerCeiling:             $o['ceiling'] ?? 5_000_000,
        );
    }

    private function assertBalanced(ImportReport $r): void
    {
        self::assertTrue($r->balanced(), 'every record read must be accounted for: ' . json_encode($r->toArray()));
    }

    /** @return array<string, array<string,mixed>> */
    private static function tree(): array
    {
        return [
            'users/u1'                    => ['name' => 'Ada'],
            'users/u1/orders/o1'          => ['total' => 10],
            'users/u2'                    => ['name' => 'Bo'],
            'users/u2/orders/o1'          => ['total' => 5],
            'users/empty'                 => [],
            'users/ghost/notes/n1'        => ['text' => 'hi'],
        ];
    }

    // ── the four acceptance scenarios, end to end ──────────────────────────

    public function test_a_full_firestore_shaped_import_lands_every_document_and_balances(): void
    {
        $report = $this->service()->import($this->plan(new FirestoreSource(new FakeFirestore(self::tree()))));

        $ids = array_keys($this->store->data['users']);
        sort($ids);
        self::assertSame(['empty', 'u1', 'u2'], $ids);
        self::assertSame([], $this->store->data['users']['empty'], 'FAILURE MODE 2: a field-less document is written, as {}');
        self::assertSame(['u1:o1', 'u2:o1'], array_keys($this->store->data['users__orders']), 'FAILURE MODE 4: same id under two parents stays two records');
        self::assertSame(['text' => 'hi'], $this->store->data['users__notes']['ghost:n1'], 'FAILURE MODE 1+2: the subtree under a parent-only path survives');
        self::assertArrayNotHasKey('ghost', $this->store->data['users'], 'a path that never was a document is not invented as one');

        self::assertSame(1, $report->missingParents);
        self::assertSame(7 - 1, $report->written);
        self::assertSame(0, $report->failed);
        self::assertTrue($report->succeeded());
        $this->assertBalanced($report);
    }

    public function test_materializing_missing_parents_is_an_explicit_opt_in(): void
    {
        $report = $this->service()->import($this->plan(
            new FirestoreSource(new FakeFirestore(self::tree())),
            ['materialize' => true],
        ));

        self::assertSame([], $this->store->data['users']['ghost']);
        self::assertSame(0, $report->missingParents);
        $this->assertBalanced($report);
    }

    /** FAILURE MODE 4: rewriting without a collision check merges two records. */
    public function test_a_rewritten_id_that_lands_on_a_real_id_is_a_collision_and_nothing_is_merged(): void
    {
        $encoded = 'x-' . bin2hex('__name__');   // what the rewrite policy produces for a reserved id

        $report = $this->service()->import($this->plan(
            ArraySource::of([
                'users/__name__' => ['who' => 'the reserved one'],
                'users/' . $encoded => ['who' => 'a genuine id that looks encoded'],
            ]),
            ['naming' => new DestinationNaming(IdPolicy::Rewrite)],
        ));

        self::assertSame(1, $report->collisions);
        self::assertSame(1, $report->written);
        self::assertSame(['who' => 'the reserved one'], $this->store->data['users'][$encoded], 'the first record is intact, not merged or overwritten');
        self::assertStringContainsString('same destination', $report->failures[0]['reason']);
        $this->assertBalanced($report);
    }

    public function test_two_collections_mapped_to_one_name_collide_instead_of_merging(): void
    {
        $report = $this->service()->import($this->plan(
            ArraySource::of(['Users/1' => ['a' => 1], 'people/1' => ['b' => 2]]),
            ['naming' => new DestinationNaming(collectionMap: ['Users' => 'users', 'people' => 'users'])],
        ));

        self::assertSame(1, $report->collisions);
        self::assertSame(['a' => 1], $this->store->data['users']['1']);
        $this->assertBalanced($report);
    }

    public function test_a_subcollection_name_that_flattens_onto_a_root_collection_name_collides(): void
    {
        // users/*/orders flattens to "users__orders", which is also a literal root collection.
        $report = $this->service()->import($this->plan(ArraySource::of([
            'users/u1/orders/o1' => ['x' => 1],
            'users__orders/u1:o1' => ['y' => 2],
        ])));

        self::assertSame(1, $report->collisions);
        self::assertSame(['x' => 1], $this->store->data['users__orders']['u1:o1']);
        $this->assertBalanced($report);
    }

    /**
     * FAILURE MODE 4 for file sources: two CSV rows with one id are two
     * records fighting for one key. This must be found by a DRY RUN, i.e. by the
     * ledger, not only by a real destination happening to report a taken id.
     */
    public function test_duplicate_ids_in_a_file_collide_in_the_ledger_and_a_dry_run_finds_them(): void
    {
        $csv = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($csv, "id,name\nA1,first\nB2,other\nA1,second\n");

        try {
            $source = fn () => new \Plugins\Import\Infrastructure\Sources\CsvSource($csv, 'people', idColumn: 'id', untyped: true);

            $dry = $this->service()->import($this->plan($source(), ['dry' => true]));
            self::assertSame(1, $dry->collisions, 'a dry run touches no destination, so only the ledger can have caught it');
            self::assertStringContainsString('same destination', $dry->failures[0]['reason']);
            self::assertStringContainsString('row 3', $dry->failures[0]['origin']);

            $real = $this->service()->import($this->plan($source()));
            self::assertSame(['name' => 'first'], $this->store->data['people']['A1'], 'the first row wins and is untouched');
            self::assertSame(1, $real->collisions);
            self::assertSame(2, $real->written);
            $this->assertBalanced($real);
        } finally {
            @unlink($csv);
        }
    }

    /**
     * The collection-level claim: two DIFFERENT collections must not share one
     * destination collection even when no two ids happen to coincide. (The test
     * above collides on the id too, so it cannot tell this guard from the id one.)
     */
    public function test_two_different_collection_shapes_cannot_share_a_destination_collection_even_with_distinct_ids(): void
    {
        $report = $this->service()->import($this->plan(ArraySource::of([
            'users/u1/orders/o1'     => ['x' => 1],       // shape users/*/orders  -> users__orders
            'users__orders/zzz'      => ['y' => 2],       // a root collection literally named users__orders
        ])));

        self::assertSame(1, $report->collisions);
        self::assertSame(['u1:o1'], array_keys($this->store->data['users__orders']), 'the second collection did not move in');
        $this->assertBalanced($report);
    }

    // ── on-existing ────────────────────────────────────────────────────────

    public function test_an_existing_foreign_document_is_a_collision_and_is_not_overwritten(): void
    {
        $this->store->data['users']['u1'] = ['name' => 'someone else, already here'];

        $report = $this->service()->import($this->plan(ArraySource::of(['users/u1' => ['name' => 'Ada']])));

        self::assertSame(1, $report->collisions);
        self::assertSame(['name' => 'someone else, already here'], $this->store->data['users']['u1']);
        self::assertNotContains('put users/u1', $this->store->log);
        $this->assertBalanced($report);
    }

    public function test_skip_and_replace_are_chosen_not_defaulted(): void
    {
        $this->store->data['users']['u1'] = ['name' => 'old'];

        $skip = $this->service()->import($this->plan(ArraySource::of(['users/u1' => ['name' => 'new']]), ['onExisting' => OnExisting::Skip]));
        self::assertSame(1, $skip->skipped);
        self::assertSame(['name' => 'old'], $this->store->data['users']['u1']);

        $replace = $this->service()->import($this->plan(ArraySource::of(['users/u1' => ['name' => 'new']]), ['onExisting' => OnExisting::Replace]));
        self::assertSame(1, $replace->replaced);
        self::assertSame(['name' => 'new'], $this->store->data['users']['u1']);
        $this->assertBalanced($skip);
        $this->assertBalanced($replace);
    }

    public function test_the_second_run_of_the_same_import_collides_unless_told_it_owns_the_rows(): void
    {
        $src = static fn () => ArraySource::of(['users/u1' => ['n' => 1], 'users/u2' => ['n' => 2]]);

        $first  = $this->service()->import($this->plan($src()));
        $second = $this->service()->import($this->plan($src()));
        $resume = $this->service()->import($this->plan($src(), ['onExisting' => OnExisting::Skip]));

        self::assertSame(2, $first->written);
        self::assertSame(2, $second->collisions);
        self::assertSame(2, $resume->skipped);
        self::assertTrue($resume->succeeded());
    }

    // ── dry run ────────────────────────────────────────────────────────────

    public function test_a_dry_run_writes_nothing_but_still_finds_collisions(): void
    {
        $report = $this->service()->import($this->plan(
            ArraySource::of(['a/1' => ['x' => 1], 'a/1/b/2' => ['y' => 2], 'users/__name__' => []]),
            ['dry' => true],
        ));

        self::assertSame([], $this->store->log);
        self::assertTrue($report->dryRun);
        self::assertSame(2, $report->written, 'counted as would-be-written');
        self::assertSame(1, $report->refused, 'the unaddressable id is found by the dry run');
        $this->assertBalanced($report);
    }

    // ── reserved field names ───────────────────────────────────────────────

    public function test_a_reserved_field_name_is_refused_visibly_by_default(): void
    {
        $report = $this->service()->import($this->plan(ArraySource::of(['users/u1' => ['id' => 'legacy', 'name' => 'A']])));

        self::assertSame(1, $report->refused);
        self::assertSame([], $this->store->data);
        self::assertStringContainsString('reserves', $report->failures[0]['reason']);
    }

    public function test_a_reserved_field_can_be_renamed_and_the_rename_is_collision_checked(): void
    {
        $ok = $this->service()->import($this->plan(
            ArraySource::of(['users/u1' => ['id' => 'legacy', 'name' => 'A']]),
            ['reserved' => ReservedFieldPolicy::Rename],
        ));

        self::assertSame(['name' => 'A', 'source_id' => 'legacy'], $this->store->data['users']['u1']);
        self::assertSame(1, $ok->written);

        $clash = $this->service()->import($this->plan(
            ArraySource::of(['users/u2' => ['id' => 'a', 'source_id' => 'b']]),
            ['reserved' => ReservedFieldPolicy::Rename],
        ));

        self::assertSame(1, $clash->refused, 'renaming over an existing field would lose one of them');
        self::assertArrayNotHasKey('u2', $this->store->data['users']);
    }

    // ── unreadable records ─────────────────────────────────────────────────

    public function test_a_record_the_source_could_not_read_fails_itself_and_the_run_continues(): void
    {
        $src = new ArraySource([
            new ImportRecord(SourcePath::fromString('t/1'), [], true, 'Field "blob" holds bytes'),
            new ImportRecord(SourcePath::fromString('t/2'), ['ok' => 1]),
        ]);

        $report = $this->service()->import($this->plan($src));

        self::assertSame(1, $report->refused);
        self::assertSame(1, $report->written);
        self::assertSame('Field "blob" holds bytes', $report->failures[0]['reason']);
        $this->assertBalanced($report);
    }

    // ── authorization ──────────────────────────────────────────────────────

    public function test_authorization_comes_first_and_nothing_is_read_without_it(): void
    {
        $source = new NeverIterated();

        try {
            $this->service(Identity::asUser('nobody', 't', ['user'], []))->import($this->plan($source));
            self::fail('expected ServiceException');
        } catch (ServiceException $e) {
            self::assertSame('import.unauthorized', $e->getMessage());
        }

        self::assertFalse($source->started);
        self::assertSame([], $this->store->log);
    }

    public function test_a_guest_cannot_import(): void
    {
        $this->expectException(ServiceException::class);
        $this->service(Identity::guest())->import($this->plan(new NeverIterated()));
    }

    public function test_the_wildcard_permission_is_enough(): void
    {
        $r = $this->service(Identity::asAdmin())->import($this->plan(ArraySource::of(['a/1' => ['x' => 1]])));

        self::assertSame(1, $r->written);
    }

    // ── failure handling ───────────────────────────────────────────────────

    public function test_a_source_that_dies_mid_run_keeps_what_was_read_and_says_so(): void
    {
        $src = ArraySource::of(
            ['a/1' => ['n' => 1], 'a/2' => ['n' => 2], 'a/3' => ['n' => 3], 'a/4' => ['n' => 4]],
            new GatewayException('network went away', layer: 'gateway.test'),
        );

        $report = $this->service()->import($this->plan($src, ['batch' => 3]));

        self::assertStringContainsString('network went away', (string) $report->aborted);
        self::assertSame(4, $report->written, 'the records already read were valid and are not thrown away');
        self::assertFalse($report->succeeded());
        $this->assertBalanced($report);
    }

    public function test_a_destination_that_dies_fails_the_batch_in_hand_and_stops(): void
    {
        $dest = new class implements ImportDestination {
            public int $calls = 0;

            public function reservedFields(): array
            {
                return [];
            }

            public function write(array $batch, OnExisting $onExisting): array
            {
                $this->calls++;

                throw new \RuntimeException('disk full');
            }

            public function describe(): string
            {
                return 'dying';
            }
        };

        $report = $this->service()->import($this->plan(
            ArraySource::of(['a/1' => [], 'a/2' => [], 'a/3' => [], 'a/4' => [], 'a/5' => []]),
            ['destination' => $dest, 'batch' => 2],
        ));

        self::assertSame(1, $dest->calls, 'it stopped; it did not keep feeding a dead destination');
        self::assertStringContainsString('disk full', (string) $report->aborted);
        self::assertSame(2, $report->failed);
        $this->assertBalanced($report);
    }

    public function test_a_destination_returning_the_wrong_number_of_results_stops_the_run(): void
    {
        $dest = new class implements ImportDestination {
            public function reservedFields(): array
            {
                return [];
            }

            public function write(array $batch, OnExisting $onExisting): array
            {
                return [];
            }

            public function describe(): string
            {
                return 'liar';
            }
        };

        $report = $this->service()->import($this->plan(ArraySource::of(['a/1' => []]), ['destination' => $dest]));

        self::assertStringContainsString('cannot be accounted for', (string) $report->aborted);
        self::assertFalse($report->succeeded());
    }

    public function test_max_failures_stops_the_run_and_still_writes_the_valid_batch(): void
    {
        $src = ArraySource::of([
            'c/ok1' => ['x' => 1], 'a/__name__' => [], 'b/__name__' => [], 'd/ok2' => ['x' => 2],
        ]);

        $report = $this->service()->import($this->plan($src, ['maxFailures' => 2, 'batch' => 10]));

        self::assertSame(2, $report->failed);
        self::assertStringContainsString('--max-failures', (string) $report->aborted);
        self::assertSame(1, $report->written, 'the record accepted before the stop is not discarded by it');
        self::assertArrayNotHasKey('d', $this->store->data, 'and nothing after the stop is read');
        $this->assertBalanced($report);
    }

    public function test_the_store_going_down_is_an_outage_not_a_thousand_refused_records(): void
    {
        $this->store->failOn = static fn (): bool => true;

        $docs = [];

        for ($i = 0; $i < 20; $i++) {
            $docs["c/{$i}"] = ['n' => $i];
        }

        $report = $this->service()->import($this->plan(ArraySource::of($docs), ['batch' => 20]));

        self::assertNotNull($report->aborted);
        self::assertLessThanOrEqual(DocumentStoreDestination::CONSECUTIVE_LIMIT, $this->store->totalDocuments() + count($this->store->log));
        $this->assertBalanced($report);
    }

    /**
     * The ledger refuses to run without its check once it is full. The record that
     * was being prepared when it said so is neither batched nor failed by the
     * normal paths — the abort has to account for it, or the report stops balancing.
     */
    public function test_a_full_ledger_stops_the_run_and_the_record_in_preparation_is_accounted_for(): void
    {
        $report = $this->service()->import($this->plan(
            ArraySource::of(['a/1' => ['n' => 1], 'a/2' => ['n' => 2], 'a/3' => ['n' => 3]]),
            ['ceiling' => 3],   // collection:a + a/1 + a/2 fill it; a/3 is the fourth claim
        ));

        self::assertStringContainsString('IMPORT_LEDGER_MAX', (string) $report->aborted);
        self::assertSame(2, $report->written, 'the records before it were fine and are kept');
        self::assertSame(1, $report->failed);
        self::assertSame('a/3', $report->failures[0]['origin']);
        self::assertStringContainsString('being prepared', $report->failures[0]['reason']);
        $this->assertBalanced($report);
    }

    public function test_failures_are_capped_in_memory_but_counted_in_full(): void
    {
        $docs = [];

        for ($i = 0; $i < 150; $i++) {
            $docs["c/{$i}"] = ['id' => 'x'];
        }

        $report = $this->service()->import($this->plan(ArraySource::of($docs), ['batch' => 50]));

        self::assertSame(150, $report->failed);
        self::assertCount(ImportReport::MAX_FAILURES_KEPT, $report->failures);
        self::assertSame(50, $report->failuresDropped);
    }

    public function test_the_report_carries_paths_and_reasons_but_no_field_values(): void
    {
        $report = $this->service()->import($this->plan(ArraySource::of(['users/u1' => ['id' => 'x', 'secret' => 'hunter2-VALUE']])));

        self::assertStringNotContainsString('hunter2-VALUE', json_encode($report->toArray()));
    }

    public function test_describe_is_credential_free(): void
    {
        self::assertStringContainsString('No credentials', $this->service()->describe());
    }
}
