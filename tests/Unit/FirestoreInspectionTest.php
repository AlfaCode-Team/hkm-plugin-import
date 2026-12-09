<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Unit;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use PHPUnit\Framework\TestCase;
use Plugins\Import\Application\Ports\FirestoreReader;
use Plugins\Import\Application\Services\FirestoreInspectionService;
use Plugins\Import\Infrastructure\Sources\FirestoreValueDecoder;
use Tests\Plugins\Import\Support\FakeFirestore;

/**
 * The read-only surface: it must see everything an import would see, refuse
 * the same callers an import refuses, and never answer with a number that is
 * really a floor.
 */
final class FirestoreInspectionTest extends TestCase
{
    /** A business with two customers, one loan, and a path that is only a parent. */
    private static function tree(): array
    {
        return [
            'businesses/b1'                  => ['name' => 'Akasente Demo'],
            'businesses/b1/customers/c1'     => ['fullName' => 'Ada',  'phoneNumber' => '+256700000001'],
            'businesses/b1/customers/c2'     => ['fullName' => 'Brian', 'phoneNumber' => '+256700000002'],
            'businesses/b1/loans/l1'         => ['loanAmount' => 500000, 'status' => 'active'],
            // `businesses/b2` is NEVER declared, so it is a parent-only path.
            'businesses/b2/customers/c9'     => ['fullName' => 'Cathy'],
        ];
    }

    private function operator(): Identity
    {
        return Identity::asUser('op', 't', ['operator'], ['data:import']);
    }

    /** A service over a reader that is already built — the common case in these tests. */
    private function service(?FirestoreReader $reader = null, ?Identity $who = null): FirestoreInspectionService
    {
        return new FirestoreInspectionService(
            identity:          $who ?? $this->operator(),
            decoder:           new FirestoreValueDecoder(true),
            makeReader:        static fn (): FirestoreReader => throw new \LogicException('must not be called: a reader was injected'),
            projectId:         'akasente-demo',
            database:          '(default)',
            credentialPresent: true,
            reader:            $reader ?? new FakeFirestore(self::tree()),
        );
    }

    /** A service that has to BUILD its reader — for the lazy/configuration paths. */
    private function lazy(
        string $projectId = 'akasente-demo',
        bool $credentialPresent = true,
        ?\Closure $makeReader = null,
        bool $emulator = false,
    ): FirestoreInspectionService {
        return new FirestoreInspectionService(
            identity:          $this->operator(),
            decoder:           new FirestoreValueDecoder(true),
            makeReader:        $makeReader ?? static fn (): FirestoreReader => throw new \RuntimeException('no HTTP client is bound'),
            projectId:         $projectId,
            database:          '(default)',
            credentialPresent: $credentialPresent,
            emulator:          $emulator,
        );
    }

    public function test_a_caller_without_the_import_permission_is_refused_before_anything_is_read(): void
    {
        $reader = new FakeFirestore(self::tree());

        try {
            $this->service($reader, Identity::asUser('nobody', 't', ['user'], []))->collections('');
            self::fail('an unprivileged caller was allowed to read a foreign database');
        } catch (ServiceException $e) {
            self::assertSame('import.unauthorized', $e->getMessage());
        }

        // The gate ran BEFORE the credential was used, not after.
        self::assertSame([], $reader->collectionCalls);
        self::assertSame([], $reader->documentCalls);
    }

    public function test_a_guest_is_refused(): void
    {
        $this->expectException(ServiceException::class);
        $this->service(null, Identity::guest())->collections('');
    }

    public function test_configured_is_false_until_a_project_and_a_credential_are_both_set(): void
    {
        self::assertFalse($this->lazy(projectId: '',  credentialPresent: false)->configured());
        self::assertFalse($this->lazy(projectId: 'p', credentialPresent: false)->configured(), 'a project with no credential is not configured');
        self::assertFalse($this->lazy(projectId: '',  credentialPresent: true)->configured(), 'a credential with no project is not configured');
        self::assertTrue($this->lazy(projectId: 'p',  credentialPresent: true)->configured());
    }

    public function test_configured_and_describe_answer_without_building_a_reader(): void
    {
        // The factory throws if called. A console rendering a "not configured"
        // panel must never pay a round trip to Google to draw it.
        $service = $this->lazy(makeReader: static fn (): FirestoreReader => throw new \LogicException('built a reader'));

        self::assertTrue($service->configured());
        self::assertStringContainsString('akasente-demo', $service->describe());
    }

    public function test_describe_names_the_project_and_the_database(): void
    {
        self::assertSame('firestore: project=akasente-demo database=(default)', $this->lazy()->describe());
        self::assertSame('firestore: not configured', $this->lazy(projectId: '', credentialPresent: false)->describe());
        self::assertStringContainsString('(emulator)', $this->lazy(emulator: true)->describe());
    }

    public function test_an_unconfigured_source_refuses_with_a_reason_naming_what_is_missing(): void
    {
        try {
            $this->lazy(projectId: '', credentialPresent: false)->collections('');
            self::fail('an unconfigured source answered');
        } catch (ServiceException $e) {
            self::assertSame('import.inspect.not_configured', $e->getMessage());
            self::assertStringContainsString('IMPORT_FIRESTORE_PROJECT_ID', (string) json_encode($e->context));
        }
    }

    public function test_a_reader_that_cannot_be_built_is_reported_as_unavailable_not_as_an_empty_database(): void
    {
        try {
            $this->lazy()->collections('');
            self::fail('a source with no HTTP client answered as though it were empty');
        } catch (ServiceException $e) {
            self::assertSame('import.inspect.unavailable', $e->getMessage());
            self::assertStringContainsString('HTTP client', (string) json_encode($e->context));
        }
    }

    public function test_collections_are_listed_across_every_page(): void
    {
        // The fake hands back ONE collection id per page, so a reader that
        // stopped at the first page would report a single collection.
        $ids = $this->service()->collections('businesses/b1');

        sort($ids);
        self::assertSame(['customers', 'loans'], $ids);
    }

    public function test_documents_are_decoded_into_plain_values(): void
    {
        $page = $this->service()->documents('businesses/b1/customers');
        $byId = [];

        foreach ($page['documents'] as $d) {
            $byId[$d['id']] = $d;
        }

        // The first page is 2 documents wide in the fake, so both land.
        self::assertArrayHasKey('c1', $byId);
        self::assertSame('Ada', $byId['c1']['fields']['fullName']);
        self::assertSame('businesses/b1/customers/c1', $byId['c1']['path']);
        self::assertTrue($byId['c1']['exists']);
        self::assertNull($byId['c1']['problem']);
    }

    public function test_a_path_that_is_only_a_parent_is_shown_and_flagged_rather_than_hidden(): void
    {
        $page = $this->service()->documents('businesses');
        $byId = [];

        foreach ($page['documents'] as $d) {
            $byId[$d['id']] = $d;
        }

        self::assertArrayHasKey('b2', $byId, 'a business that exists only as a parent vanished from the review');
        self::assertFalse($byId['b2']['exists']);
        self::assertSame([], $byId['b2']['fields']);

        // And its subtree is still reachable — which is the whole reason it
        // must appear: b2 has a customer.
        self::assertSame(['customers'], $this->service()->collections('businesses/b2'));
    }

    public function test_a_value_this_importer_cannot_decode_is_reported_not_dropped(): void
    {
        $reader = new class implements FirestoreReader {
            public function listCollectionIds(string $parentDocument, ?string $pageToken): array
            {
                return ['ids' => [], 'nextPageToken' => null];
            }

            public function listDocuments(string $collection, ?string $pageToken): array
            {
                return [
                    'documents' => [[
                        'name'       => $this->documentsPrefix() . 'things/t1',
                        'createTime' => '2024-01-01T00:00:00Z',
                        // A value type no decoder branch claims.
                        'fields'     => ['odd' => ['quantumValue' => 'spooky']],
                    ]],
                    'nextPageToken' => null,
                ];
            }

            public function documentsPrefix(): string
            {
                return 'projects/test/databases/(default)/documents/';
            }

            public function describe(): string
            {
                return 'raw';
            }
        };

        $page = $this->service($reader)->documents('things');

        self::assertCount(1, $page['documents'], 'the undecodable document was dropped from the review');
        self::assertSame('t1', $page['documents'][0]['id']);
        self::assertNotNull($page['documents'][0]['problem']);
        self::assertStringContainsString('quantumValue', (string) $page['documents'][0]['problem']);
    }

    public function test_counting_walks_every_page(): void
    {
        self::assertSame(
            ['count' => 2, 'truncated' => false],
            $this->service()->countDocuments('businesses/b1/customers'),
        );
    }

    public function test_a_count_that_hit_its_ceiling_says_so_rather_than_reporting_a_floor_as_a_total(): void
    {
        // Five documents, pages of 2 — so a ceiling of 1 stops with more left.
        $many = [];

        for ($i = 1; $i <= 5; $i++) {
            $many["businesses/b1/customers/c{$i}"] = ['fullName' => 'Person ' . $i];
        }

        $service = $this->service(new FakeFirestore($many));

        $stopped = $service->countDocuments('businesses/b1/customers', ceiling: 1);
        self::assertTrue($stopped['truncated'], 'a bounded count reported itself as a complete total');
        self::assertLessThan(5, $stopped['count'], 'the ceiling did not stop the walk');

        // And with room to finish, the same call is exact and says so.
        $whole = $service->countDocuments('businesses/b1/customers', ceiling: 1000);
        self::assertSame(['count' => 5, 'truncated' => false], $whole);
    }

    public function test_a_ceiling_below_one_is_refused_rather_than_looping(): void
    {
        $this->expectException(ServiceException::class);
        $this->service()->countDocuments('businesses', ceiling: 0);
    }
}
