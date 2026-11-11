<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Ports;

use Plugins\Import\Domain\OnExisting;

interface ImportDestination
{
    /**
     * Field NAMES this destination will not accept in a document body, because
     * it keeps the id there (`id`, `_id`). The service refuses or renames them
     * — visibly — before they reach a write.
     *
     * @return list<string>
     */
    public function reservedFields(): array;

    /**
     * Write a batch. One result per input, in order.
     *
     * An implementation reports a per-record problem as a RESULT
     * ({@see WriteOutcome::Refused}, {@see WriteOutcome::Collision}) and
     * throws only for a failure of the destination itself, in which case
     * nothing from the batch may remain written where the destination is
     * transactional.
     *
     * @param list<DestinationWrite> $batch
     * @return list<WriteResult>
     */
    public function write(array $batch, OnExisting $onExisting): array;

    public function describe(): string;
}
