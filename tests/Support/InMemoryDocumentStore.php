<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\Document\DocumentIndex;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\Document\DocumentPage;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\Document\DocumentQuery;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\Document\DocumentRecord;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\Document\DocumentStoreCapability;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\Document\DocumentStoreException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\Document\IndexResult;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DocumentStorePort;

/**
 * A DocumentStorePort that is only as clever as the importer needs: create()
 * reports a taken id, put() replaces, and a body containing id/_id is refused
 * the way both real adapters refuse it.
 */
final class InMemoryDocumentStore implements DocumentStorePort
{
    /** @var array<string, array<string, array<string,mixed>>> */
    public array $data = [];

    /** @var list<string> every write, in order: "create users/u1", "put …" */
    public array $log = [];

    public ?\Closure $failOn = null;

    public function get(string $collection, string $id): ?DocumentRecord
    {
        return isset($this->data[$collection][$id]) ? new DocumentRecord($id, $this->data[$collection][$id]) : null;
    }

    public function find(DocumentQuery $query): DocumentPage
    {
        throw new \LogicException('not needed');
    }

    public function count(DocumentQuery $query): int
    {
        throw new \LogicException('not needed');
    }

    public function insert(string $collection, array $document): string
    {
        throw new \LogicException('not needed');
    }

    public function create(string $collection, string $id, array $document): bool
    {
        $this->check($collection, $id, $document);
        $this->log[] = "create {$collection}/{$id}";

        if (isset($this->data[$collection][$id])) {
            return false;
        }

        $this->data[$collection][$id] = $document;

        return true;
    }

    public function put(string $collection, string $id, array $document): void
    {
        $this->check($collection, $id, $document);
        $this->log[] = "put {$collection}/{$id}";
        $this->data[$collection][$id] = $document;
    }

    public function patch(string $collection, string $id, array $set, array $unset = []): bool
    {
        throw new \LogicException('not needed');
    }

    public function increment(string $collection, string $id, string $field, int|float $by = 1): bool
    {
        throw new \LogicException('not needed');
    }

    public function delete(string $collection, string $id): bool
    {
        unset($this->data[$collection][$id]);

        return true;
    }

    public function ensureIndex(DocumentIndex $index): IndexResult
    {
        throw new \LogicException('not needed');
    }

    public function dropIndex(string $collection, string $name): bool
    {
        throw new \LogicException('not needed');
    }

    public function listIndexes(string $collection): array
    {
        return [];
    }

    public function supports(DocumentStoreCapability $capability): bool
    {
        return false;
    }

    public function describe(): string
    {
        return 'in-memory test store';
    }

    public function totalDocuments(): int
    {
        return array_sum(array_map('count', $this->data));
    }

    /** @param array<string,mixed> $document */
    private function check(string $collection, string $id, array $document): void
    {
        if ($this->failOn !== null && ($this->failOn)($collection, $id) === true) {
            throw new DocumentStoreException('simulated store failure', 'write');
        }

        if (\array_key_exists('id', $document) || \array_key_exists('_id', $document)) {
            throw new DocumentStoreException('A document body may not contain "_id" or "id".', 'encode');
        }
    }
}
