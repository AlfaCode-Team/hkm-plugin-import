<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use MongoDB\Driver\Command;
use MongoDB\Driver\Manager;
use PHPUnit\Framework\TestCase;
use Plugins\Import\Application\Services\ImportPlan;
use Plugins\Import\Application\Services\ImportService;
use Plugins\Import\Domain\DestinationNaming;
use Plugins\Import\Domain\OnExisting;
use Plugins\Import\Infrastructure\Persistence\DocumentStoreDestination;
use Plugins\Import\Infrastructure\Sources\FirestoreSource;
use Plugins\MongoDb\Infrastructure\MongoDocumentStore;
use Tests\Plugins\Import\Support\ArraySource;
use Tests\Plugins\Import\Support\FakeFirestore;
use Tests\Plugins\Import\Support\FrozenClock;

/**
 * Into a REAL MongoDB, through the mongodb plugin's real DocumentStorePort
 * adapter. Skipped — with the reason — when the extension, the adapter checkout
 * or a server is missing.
 *
 * Set IMPORT_TEST_MONGODB_URI to point at a server (default 127.0.0.1:27017).
 * The database is a RANDOM name starting with `hkm_import_test_`, created by this
 * test and dropped by it; the drop refuses any name without that prefix.
 */
final class MongoDestinationTest extends TestCase
{
    private ?Manager $manager = null;
    private string $database  = '';
    private ?MongoDocumentStore $store = null;
    private bool $ready = false;

    protected function setUp(): void
    {
        if (!\extension_loaded('mongodb')) {
            self::markTestSkipped('ext-mongodb is not loaded.');
        }

        if (!class_exists(MongoDocumentStore::class)) {
            self::markTestSkipped('the sibling hkm-plugin-mongodb checkout is not available.');
        }

        $uri = getenv('IMPORT_TEST_MONGODB_URI') ?: 'mongodb://127.0.0.1:27017';

        $this->manager  = new Manager($uri, ['serverSelectionTimeoutMS' => 1500]);
        $this->database = 'hkm_import_test_' . bin2hex(random_bytes(4));

        try {
            $this->manager->executeCommand($this->database, new Command(['ping' => 1]));
        } catch (\Throwable) {
            self::markTestSkipped("No MongoDB server at {$uri}. Start one, or set IMPORT_TEST_MONGODB_URI.");
        }

        $this->store = new MongoDocumentStore($this->manager, $this->database);
        $this->ready = true;
    }

    protected function tearDown(): void
    {
        if ($this->ready && str_starts_with($this->database, 'hkm_import_test_')) {
            $this->manager->executeCommand($this->database, new Command(['dropDatabase' => 1]));
        }
    }

    private function service(): ImportService
    {
        return new ImportService(Identity::asUser('op', 't', ['operator'], ['data:import']), new FrozenClock());
    }

    private function plan(\Plugins\Import\Application\Ports\ImportSource $s, OnExisting $on = OnExisting::Fail): ImportPlan
    {
        return new ImportPlan($s, new DocumentStoreDestination($this->store), new DestinationNaming(), $on, batchSize: 4);
    }

    /** @return array<string,array<string,mixed>> */
    private static function tree(): array
    {
        return [
            'users/u1'             => ['name' => 'Ada', 'tags' => ['a', 'b'], 'address' => ['city' => 'London']],
            'users/u1/orders/o1'   => ['total' => 10],
            'users/u2'             => ['name' => 'Bo'],
            'users/u2/orders/o1'   => ['total' => 5],
            'users/empty'          => [],
            'users/ghost/notes/n1' => ['text' => 'hi'],
        ];
    }

    public function test_a_firestore_shaped_tree_lands_in_mongodb_with_all_four_guards_visible(): void
    {
        $report = $this->service()->import($this->plan(new FirestoreSource(new FakeFirestore(self::tree(), [1, 2]))));

        self::assertSame(0, $report->failed, json_encode($report->toArray()));
        self::assertTrue($report->balanced());

        self::assertSame(['name' => 'Ada', 'tags' => ['a', 'b'], 'address' => ['city' => 'London']], $this->store->get('users', 'u1')?->data);
        self::assertSame([], $this->store->get('users', 'empty')?->data, 'the field-less document exists');
        self::assertNull($this->store->get('users', 'ghost'), 'the parent-only path was not invented');
        self::assertSame(['total' => 10], $this->store->get('users__orders', 'u1:o1')?->data);
        self::assertSame(['total' => 5], $this->store->get('users__orders', 'u2:o1')?->data, 'same order id, different parent: both kept');
        self::assertSame(['text' => 'hi'], $this->store->get('users__notes', 'ghost:n1')?->data, 'the subtree of a parent-only path survived');
    }

    public function test_an_existing_mongodb_document_is_a_collision_and_is_not_overwritten(): void
    {
        $this->store->put('users', 'u1', ['name' => 'ALREADY HERE']);

        $report = $this->service()->import($this->plan(ArraySource::of(['users/u1' => ['name' => 'Ada']])));

        self::assertSame(1, $report->collisions);
        self::assertSame(['name' => 'ALREADY HERE'], $this->store->get('users', 'u1')?->data);
    }

    public function test_replace_and_skip_against_the_real_store(): void
    {
        $this->store->put('users', 'u1', ['name' => 'old']);

        $skip = $this->service()->import($this->plan(ArraySource::of(['users/u1' => ['name' => 'new']]), OnExisting::Skip));
        self::assertSame(1, $skip->skipped);
        self::assertSame(['name' => 'old'], $this->store->get('users', 'u1')?->data);

        $replace = $this->service()->import($this->plan(ArraySource::of(['users/u1' => ['name' => 'new']]), OnExisting::Replace));
        self::assertSame(1, $replace->replaced);
        self::assertSame(['name' => 'new'], $this->store->get('users', 'u1')?->data);
    }

    public function test_a_field_named_id_is_refused_by_the_importer_before_mongodb_ever_sees_it(): void
    {
        $report = $this->service()->import($this->plan(ArraySource::of(['users/u1' => ['_id' => 'x', 'name' => 'A']])));

        self::assertSame(1, $report->refused);
        self::assertNull($this->store->get('users', 'u1'));
    }

    public function test_a_resumed_import_completes_without_duplicating_or_overwriting(): void
    {
        $src = static fn () => new FirestoreSource(new FakeFirestore(self::tree()));

        $first  = $this->service()->import($this->plan($src()));
        $resume = $this->service()->import($this->plan($src(), OnExisting::Skip));

        self::assertSame(6, $first->written);
        self::assertSame(6, $resume->skipped);
        self::assertSame(0, $resume->written);
        self::assertTrue($resume->succeeded());
    }
}
