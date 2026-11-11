<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Sources;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException;
use Plugins\Import\Application\Pagination\TokenPager;
use Plugins\Import\Application\Ports\FirestoreReader;
use Plugins\Import\Application\Ports\ImportSource;
use Plugins\Import\Domain\ImportRecord;
use Plugins\Import\Domain\SourcePath;

/**
 * Every document in a Firestore database, subcollections included.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * THE THREE TRAVERSAL RULES, AND WHERE EACH IS ENFORCED
 * ════════════════════════════════════════════════════════════════════════════
 *
 * 1. SUBCOLLECTIONS ARE LISTED PER DOCUMENT.
 *    `listCollectionIds` on the database root returns root collections only. A
 *    sweep of those finds every top-level document and not one document below
 *    them, and reports success. So {@see walk()} asks, for EVERY document it
 *    yields, "which collections live under you?" and recurses.
 *
 * 2. A DOCUMENT WITH NO FIELDS IS STILL A DOCUMENT.
 *    Appwrite's importer does `if (!isset($row['fields'])) continue;`. A
 *    Firestore document with no `fields` key is one of two things — a real
 *    document whose map is empty, or a path that has NO document and exists
 *    only because something is nested beneath it (the listing shows it only
 *    with `showMissing=true`). Skipping either drops its entire subtree. Here
 *    both are yielded, both are traversed; the second is marked
 *    `exists = false` so it is not WRITTEN as a document it never was.
 *
 * 3. PAGINATION IS TOKEN-ONLY — {@see TokenPager}.
 */
final class FirestoreSource implements ImportSource
{
    /**
     * @param list<string> $onlyCollections root collections to import; empty = all
     */
    public function __construct(
        private readonly FirestoreReader $reader,
        private readonly FirestoreValueDecoder $decoder = new FirestoreValueDecoder(),
        private readonly array $onlyCollections = [],
        private readonly int $maxDepth = 100,
        private readonly int $maxPages = 1_000_000,
    ) {}

    public function records(): iterable
    {
        yield from $this->walk('', 0);
    }

    public function describe(): string
    {
        return $this->reader->describe();
    }

    /** @return \Generator<int, ImportRecord> */
    private function walk(string $parentDocument, int $depth): \Generator
    {
        if ($depth > $this->maxDepth) {
            throw new GatewayException(
                \sprintf('Firestore nesting passed %d levels at "%s"; stopping instead of recursing without end.', $this->maxDepth, $parentDocument),
                layer: 'gateway.import.firestore',
            );
        }

        foreach ($this->collectionIds($parentDocument, $depth) as $collectionId) {
            $collection = $parentDocument === '' ? $collectionId : $parentDocument . '/' . $collectionId;

            $documents = TokenPager::items(
                function (?string $token) use ($collection): array {
                    $page = $this->reader->listDocuments($collection, $token);

                    return [$page['documents'], $page['nextPageToken']];
                },
                $this->maxPages,
            );

            foreach ($documents as $document) {
                $path = $this->pathOf($document);

                yield $this->recordOf($path, $document);

                // RULE 1 and RULE 2: always descend, whatever the document held.
                yield from $this->walk($path->toString(), $depth + 1);
            }
        }
    }

    /** @return list<string> */
    private function collectionIds(string $parentDocument, int $depth): array
    {
        $ids = [];

        foreach (TokenPager::items(
            function (?string $token) use ($parentDocument): array {
                $page = $this->reader->listCollectionIds($parentDocument, $token);

                return [$page['ids'], $page['nextPageToken']];
            },
            $this->maxPages,
        ) as $id) {
            $ids[] = (string) $id;
        }

        if ($depth === 0 && $this->onlyCollections !== []) {
            $ids = array_values(array_intersect($ids, $this->onlyCollections));
        }

        return $ids;
    }

    /** @param array<string,mixed> $document */
    private function pathOf(array $document): SourcePath
    {
        $name   = (string) ($document['name'] ?? '');
        $prefix = $this->reader->documentsPrefix();

        // Not guessed: a name that does not carry the expected prefix is not a
        // document of THIS database, and slicing it blindly would invent a path.
        if (!str_starts_with($name, $prefix) || \strlen($name) === \strlen($prefix)) {
            throw new GatewayException(
                'Firestore returned a document whose name does not belong to the database being imported.',
                layer: 'gateway.import.firestore',
            );
        }

        return SourcePath::of(explode('/', substr($name, \strlen($prefix))));
    }

    /** @param array<string,mixed> $document */
    private function recordOf(SourcePath $path, array $document): ImportRecord
    {
        // A document that EXISTS carries create/update times; a path that is
        // only a parent of other documents carries neither (and no fields).
        // `fields` absent proves nothing — an empty map is absent too.
        $exists = isset($document['createTime']) || isset($document['updateTime']);

        try {
            $fields = $this->decoder->fields(\is_array($document['fields'] ?? null) ? $document['fields'] : []);
        } catch (UnrepresentableValue $e) {
            return new ImportRecord($path, [], $exists, $e->getMessage());
        }

        return new ImportRecord($path, $fields, $exists);
    }
}
