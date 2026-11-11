<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Support;

use Plugins\Import\Application\Ports\FirestoreReader;

/**
 * A Firestore tree behind the two listing calls, behaving the way the REAL
 * service is documented to behave where importers go wrong:
 *
 *  - a path that has NO document but has something nested under it is listed
 *    (as a document with no fields and no createTime) — Firestore's
 *    "missing document" — and only when `showMissing` semantics apply;
 *  - a REAL document with no fields also arrives with no `fields` key, but WITH
 *    a createTime;
 *  - pages are of UNEVEN size, and a short page can still carry a token.
 *
 * Declare existing documents as path => plain fields. A document that is only a
 * parent of declared ones is simply not declared.
 */
final class FakeFirestore implements FirestoreReader
{
    private const PREFIX = 'projects/test/databases/(default)/documents/';

    /** @var list<array{string, ?string}> */
    public array $documentCalls = [];
    /** @var list<array{string, ?string}> */
    public array $collectionCalls = [];

    /**
     * @param array<string, array<string,mixed>> $documents path => plain fields (existing documents)
     * @param list<int> $pageSizes document page sizes, cycled — uneven on purpose
     */
    public function __construct(
        private readonly array $documents,
        private readonly array $pageSizes = [2, 1, 3],
        private readonly int $collectionPageSize = 1,
    ) {}

    public function listCollectionIds(string $parentDocument, ?string $pageToken): array
    {
        $this->collectionCalls[] = [$parentDocument, $pageToken];

        $names = [];
        $depth = $parentDocument === '' ? 0 : substr_count($parentDocument, '/') + 1;

        foreach ($this->allPaths() as $path) {
            $segments = explode('/', $path);

            if (\count($segments) <= $depth + 1) {
                continue;
            }

            if ($parentDocument === '' || str_starts_with($path, $parentDocument . '/')) {
                $names[$segments[$depth]] = true;
            }
        }

        $names = array_keys($names);
        sort($names);

        return $this->page($names, $pageToken, [$this->collectionPageSize], 'ids');
    }

    public function listDocuments(string $collection, ?string $pageToken): array
    {
        $this->documentCalls[] = [$collection, $pageToken];

        $depth = substr_count($collection, '/') + 2;
        $ids   = [];

        foreach ($this->allPaths() as $path) {
            $segments = explode('/', $path);

            if (\count($segments) >= $depth && str_starts_with($path, $collection . '/')) {
                $ids[$segments[$depth - 1]] = $collection . '/' . $segments[$depth - 1];
            }
        }

        ksort($ids);

        $docs = [];

        foreach (array_values($ids) as $docPath) {
            $docs[] = $this->wire($docPath);
        }

        return $this->page($docs, $pageToken, $this->pageSizes, 'documents');
    }

    public function documentsPrefix(): string
    {
        return self::PREFIX;
    }

    public function describe(): string
    {
        return 'fake firestore';
    }

    /** @return list<string> every declared path AND every ancestor document of one */
    private function allPaths(): array
    {
        $paths = [];

        foreach (array_keys($this->documents) as $path) {
            $segments = explode('/', $path);

            for ($i = 2; $i <= \count($segments); $i += 2) {
                $paths[implode('/', \array_slice($segments, 0, $i))] = true;
            }
        }

        return array_keys($paths);
    }

    /** @return array<string,mixed> */
    private function wire(string $docPath): array
    {
        $doc = ['name' => self::PREFIX . $docPath];

        if (\array_key_exists($docPath, $this->documents)) {
            $doc['createTime'] = '2024-01-01T00:00:00Z';
            $doc['updateTime'] = '2024-01-01T00:00:00Z';

            if ($this->documents[$docPath] !== []) {
                $doc['fields'] = self::encodeFields($this->documents[$docPath]);
            }
        }

        return $doc;
    }

    /**
     * @param list<mixed> $items
     * @param list<int>   $sizes
     * @return array<string,mixed>
     */
    private function page(array $items, ?string $token, array $sizes, string $key): array
    {
        // The token is OPAQUE to the client. Internally it is "<offset>:<pageNo>".
        [$offset, $pageNo] = $token === null ? [0, 0] : array_map('intval', explode(':', $token));

        $size  = $sizes[$pageNo % \count($sizes)];
        $slice = \array_slice($items, $offset, $size);
        $next  = $offset + $size < \count($items) ? ($offset + $size) . ':' . ($pageNo + 1) : null;

        return [$key => $slice, 'nextPageToken' => $next];
    }

    /** @param array<string,mixed> $fields @return array<string,array<string,mixed>> */
    public static function encodeFields(array $fields): array
    {
        return array_map(self::encode(...), $fields);
    }

    /** @return array<string,mixed> */
    public static function encode(mixed $v): array
    {
        return match (true) {
            $v === null                              => ['nullValue' => null],
            \is_bool($v)                             => ['booleanValue' => $v],
            \is_int($v)                              => ['integerValue' => (string) $v],
            \is_float($v)                            => ['doubleValue' => $v],
            \is_string($v)                           => ['stringValue' => $v],
            $v instanceof \DateTimeInterface         => ['timestampValue' => $v->format('Y-m-d\TH:i:s.u\Z')],
            \is_array($v) && array_is_list($v)       => ['arrayValue' => $v === [] ? [] : ['values' => array_map(self::encode(...), $v)]],
            \is_array($v) && isset($v['__bytes'])    => ['bytesValue' => base64_encode((string) $v['__bytes'])],
            \is_array($v) && isset($v['__geo'])      => ['geoPointValue' => $v['__geo']],
            \is_array($v)                            => ['mapValue' => $v === [] ? [] : ['fields' => self::encodeFields($v)]],
            default                                  => throw new \LogicException('cannot encode'),
        };
    }
}
