<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Unit;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException;
use PHPUnit\Framework\TestCase;
use Plugins\Import\Domain\ImportRecord;
use Plugins\Import\Infrastructure\Sources\FirestoreSource;
use Plugins\Import\Infrastructure\Sources\FirestoreValueDecoder;
use Tests\Plugins\Import\Support\FakeFirestore;

/**
 * Failure modes 1, 2 and 3 against a fixture shaped like Firestore: nested
 * subcollections, a document with no fields, a path with NO document at all,
 * and pages of uneven size that carry tokens.
 */
final class FirestoreSourceTest extends TestCase
{
    /** @return array<string, array<string,mixed>> */
    private static function tree(): array
    {
        return [
            'users/u1'                          => ['name' => 'Ada'],
            'users/u1/orders/o1'                => ['total' => 10],
            'users/u1/orders/o2'                => ['total' => 20],
            'users/u1/orders/o1/lines/l1'       => ['sku' => 'x'],   // three levels down
            'users/u2'                          => ['name' => 'Bo'],
            'users/u2/orders/o1'                => ['total' => 5],   // same id as u1's o1
            'users/empty'                       => [],               // REAL document, no fields
            'users/ghost/notes/n1'              => ['text' => 'hi'], // `users/ghost` has NO document
            'settings/app'                      => ['theme' => 'dark'],
        ];
    }

    /** @return array<string, ImportRecord> keyed by path */
    private function read(FakeFirestore $fs, array $only = []): array
    {
        $out = [];

        foreach ((new FirestoreSource($fs, onlyCollections: $only))->records() as $r) {
            $out[$r->path->toString()] = $r;
        }

        return $out;
    }

    /** FAILURE MODE 1 */
    public function test_subcollections_are_traversed_per_document_at_every_depth(): void
    {
        $got = $this->read(new FakeFirestore(self::tree()));

        foreach ([
            'users/u1/orders/o1', 'users/u1/orders/o2', 'users/u2/orders/o1',
            'users/u1/orders/o1/lines/l1', 'users/ghost/notes/n1',
        ] as $path) {
            self::assertArrayHasKey($path, $got, "{$path} lives below the root collections and must be found");
        }
    }

    public function test_a_root_only_sweep_would_have_missed_them(): void
    {
        // The control for the test above: what a collection-level sweep sees.
        $rootOnly = array_filter(
            array_keys(self::tree()),
            static fn (string $p): bool => substr_count($p, '/') === 1,
        );

        self::assertNotContains('users/u1/orders/o1', $rootOnly);
        self::assertGreaterThan(count($rootOnly), count($this->read(new FakeFirestore(self::tree()))));
    }

    /** FAILURE MODE 2 */
    public function test_a_real_document_with_no_fields_is_yielded_as_an_existing_empty_document(): void
    {
        $got = $this->read(new FakeFirestore(self::tree()));

        self::assertArrayHasKey('users/empty', $got);
        self::assertTrue($got['users/empty']->exists);
        self::assertSame([], $got['users/empty']->fields);
    }

    /** FAILURE MODE 2 — the one whose subtree is lost */
    public function test_a_path_with_no_document_is_yielded_flagged_missing_and_its_subtree_is_still_read(): void
    {
        $got = $this->read(new FakeFirestore(self::tree()));

        self::assertArrayHasKey('users/ghost', $got, 'the parent path appears in the listing (showMissing)');
        self::assertFalse($got['users/ghost']->exists, 'it never was a document');
        self::assertArrayHasKey('users/ghost/notes/n1', $got, 'and skipping it would have lost this');
        self::assertSame(['text' => 'hi'], $got['users/ghost/notes/n1']->fields);
    }

    /** FAILURE MODE 3, end to end through the source */
    public function test_uneven_pages_that_carry_tokens_lose_nothing(): void
    {
        $tree = [];

        for ($i = 1; $i <= 11; $i++) {
            $tree[sprintf('items/i%02d', $i)] = ['n' => $i];
        }

        foreach ([[1], [2, 1], [3, 1, 2], [5], [1, 7]] as $sizes) {
            $fs  = new FakeFirestore($tree, $sizes);
            $got = $this->read($fs);

            self::assertCount(11, $got, 'page pattern ' . json_encode($sizes));
        }
    }

    public function test_every_request_after_the_first_carries_only_the_token_the_server_issued(): void
    {
        $fs = new FakeFirestore(self::tree(), [1]);
        $this->read($fs);

        foreach ($fs->documentCalls as [, $token]) {
            self::assertTrue($token === null || preg_match('/^\d+:\d+$/', $token) === 1);
        }

        // The source cannot have invented a token: it never learns the format.
        $issued = array_filter(array_column($fs->documentCalls, 1));
        self::assertNotEmpty($issued);
    }

    public function test_collection_ids_are_paged_by_token_too(): void
    {
        // Three root collections, one id per page.
        $fs  = new FakeFirestore(['a/1' => [], 'b/1' => [], 'c/1' => []], [10], collectionPageSize: 1);
        $got = $this->read($fs);

        self::assertCount(3, $got);
    }

    public function test_only_the_named_root_collections_are_read_but_their_subtrees_are_whole(): void
    {
        $got = $this->read(new FakeFirestore(self::tree()), ['users']);

        self::assertArrayNotHasKey('settings/app', $got);
        self::assertArrayHasKey('users/u1/orders/o1/lines/l1', $got);
    }

    public function test_values_are_decoded_exactly_from_the_typed_wire_format(): void
    {
        $fs = new FakeFirestore(['t/1' => [
            's' => 'x', 'i' => 5, 'f' => 1.5, 'b' => true, 'n' => null,
            'list' => [1, 'a'], 'map' => ['k' => ['deep' => 1]], 'emptyMap' => [], 'emptyList' => [],
            'geo' => ['__geo' => ['latitude' => 1.5]],
            'when' => new \DateTimeImmutable('2024-05-06T07:08:09Z'),
        ]]);

        $f = $this->read($fs)['t/1']->fields;

        self::assertSame('x', $f['s']);
        self::assertSame(5, $f['i']);
        self::assertSame(1.5, $f['f']);
        self::assertTrue($f['b']);
        self::assertNull($f['n']);
        self::assertSame([1, 'a'], $f['list']);
        self::assertSame(['k' => ['deep' => 1]], $f['map'], 'a map is a map, not json_encode()d wire form');
        self::assertSame([], $f['emptyMap']);
        self::assertSame([], $f['emptyList']);
        self::assertSame(['latitude' => 1.5, 'longitude' => 0.0], $f['geo'], 'a zero coordinate is omitted on the wire');
        self::assertInstanceOf(\DateTimeImmutable::class, $f['when']);
        self::assertSame('2024-05-06T07:08:09+00:00', $f['when']->format('c'));
    }

    public function test_bytes_are_refused_by_default_and_the_record_fails_but_its_subtree_survives(): void
    {
        $fs = new FakeFirestore([
            'f/1'          => ['blob' => ['__bytes' => "\x00\x01"]],
            'f/1/sub/s1'   => ['ok' => true],
        ]);

        $got = $this->read($fs);

        self::assertNotNull($got['f/1']->problem);
        self::assertStringContainsString('blob', (string) $got['f/1']->problem);
        self::assertSame([], $got['f/1']->fields);
        self::assertArrayHasKey('f/1/sub/s1', $got);
        self::assertNull($got['f/1/sub/s1']->problem);
    }

    public function test_bytes_can_be_carried_as_base64_when_asked(): void
    {
        $fs  = new FakeFirestore(['f/1' => ['blob' => ['__bytes' => "\x00\x01"]]]);
        $rec = iterator_to_array((new FirestoreSource($fs, new FirestoreValueDecoder(true)))->records(), false)[0];

        self::assertNull($rec->problem);
        self::assertSame(base64_encode("\x00\x01"), $rec->fields['blob']);
    }

    public function test_a_document_name_outside_the_database_is_refused_not_sliced(): void
    {
        $fs = new class implements \Plugins\Import\Application\Ports\FirestoreReader {
            public function listCollectionIds(string $p, ?string $t): array
            {
                return ['ids' => $p === '' ? ['c'] : [], 'nextPageToken' => null];
            }

            public function listDocuments(string $c, ?string $t): array
            {
                return ['documents' => [['name' => 'projects/OTHER/databases/(default)/documents/c/1']], 'nextPageToken' => null];
            }

            public function documentsPrefix(): string
            {
                return 'projects/test/databases/(default)/documents/';
            }

            public function describe(): string
            {
                return 'x';
            }
        };

        $this->expectException(GatewayException::class);
        iterator_to_array((new FirestoreSource($fs))->records());
    }

    public function test_runaway_nesting_stops_at_the_depth_ceiling(): void
    {
        $path = implode('/', array_fill(0, 12, 'a/1'));
        $fs   = new FakeFirestore([$path => []]);

        $this->expectException(GatewayException::class);
        $this->expectExceptionMessage('nesting passed');

        iterator_to_array((new FirestoreSource($fs, maxDepth: 3))->records());
    }

    public function test_describe_carries_no_credential(): void
    {
        self::assertSame('fake firestore', (new FirestoreSource(new FakeFirestore([])))->describe());
    }
}
