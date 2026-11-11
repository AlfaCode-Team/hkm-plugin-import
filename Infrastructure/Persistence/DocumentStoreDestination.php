<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\Document\DocumentStoreException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DocumentStorePort;
use Plugins\Import\Application\Ports\DestinationWrite;
use Plugins\Import\Application\Ports\ImportDestination;
use Plugins\Import\Application\Ports\WriteOutcome;
use Plugins\Import\Application\Ports\WriteResult;
use Plugins\Import\Domain\OnExisting;

/**
 * Writes through DocumentStorePort — MongoDB, Firestore, or anything that
 * adapter is written for.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * `create()`, NOT `put()`
 * ════════════════════════════════════════════════════════════════════════════
 *
 * `put()` is create-or-REPLACE. Using it as the default write would make a
 * second document with an existing id overwrite the first without a word, which
 * is the merge failure mode 4 forbids. `create()` returns false when the id is
 * taken, and that false is reported as a COLLISION. `put()` is used only when
 * the operator said `--on-existing=replace`.
 *
 * The port has no transactions (by design: Mongo needs a replica set for them,
 * Firestore always has them), so each document is its own unit of work and a
 * batch here is a grouping, not an atomic block. A run that dies half way leaves
 * the documents already written; resume it with `--on-existing=skip`.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * A refusal is not an outage
 * ────────────────────────────────────────────────────────────────────────────
 * A DocumentStoreException for one document (a field name the store rejects, a
 * document over the size limit) is reported against THAT record. But the same
 * exception type also means "the store is down", and counting every record
 * refused through an outage would end in a report of a million refusals. After
 * {@see self::CONSECUTIVE_LIMIT} failures in a row the exception is rethrown and
 * the run stops.
 */
final class DocumentStoreDestination implements ImportDestination
{
    public const CONSECUTIVE_LIMIT = 5;

    public function __construct(private readonly DocumentStorePort $store) {}

    public function reservedFields(): array
    {
        return ['id', '_id'];
    }

    public function write(array $batch, OnExisting $onExisting): array
    {
        $results     = [];
        $consecutive = 0;

        foreach ($batch as $write) {
            try {
                $results[]   = $this->one($write, $onExisting);
                $consecutive = 0;
            } catch (DocumentStoreException | \InvalidArgumentException $e) {
                if (++$consecutive >= self::CONSECUTIVE_LIMIT) {
                    throw $e;
                }

                $results[] = WriteResult::refused($e->getMessage());
            }
        }

        return $results;
    }

    public function describe(): string
    {
        return 'document store: ' . $this->store->describe();
    }

    private function one(DestinationWrite $write, OnExisting $onExisting): WriteResult
    {
        if ($this->store->create($write->collection, $write->id, $write->fields)) {
            return WriteResult::of(WriteOutcome::Written);
        }

        return match ($onExisting) {
            OnExisting::Fail    => WriteResult::of(
                WriteOutcome::Collision,
                \sprintf('The destination already holds %s/%s, and this run did not write it.', $write->collection, $write->id),
            ),
            OnExisting::Skip    => WriteResult::of(WriteOutcome::Skipped),
            OnExisting::Replace => $this->replace($write),
        };
    }

    private function replace(DestinationWrite $write): WriteResult
    {
        $this->store->put($write->collection, $write->id, $write->fields);

        return WriteResult::of(WriteOutcome::Replaced);
    }
}
