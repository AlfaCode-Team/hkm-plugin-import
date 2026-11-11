<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Services;

use Plugins\Import\Application\Ports\ImportDestination;
use Plugins\Import\Application\Ports\ImportSource;
use Plugins\Import\Domain\DestinationNaming;
use Plugins\Import\Domain\OnExisting;
use Plugins\Import\Domain\ReservedFieldPolicy;

final readonly class ImportPlan
{
    public function __construct(
        public ImportSource $source,
        public ImportDestination $destination,
        public DestinationNaming $naming,
        public OnExisting $onExisting = OnExisting::Fail,
        public ReservedFieldPolicy $reservedFields = ReservedFieldPolicy::Refuse,
        /** Write a path that is only a parent of other documents, as an empty document. Off: it never existed. */
        public bool $materializeMissingParents = false,
        /** Read, name and collision-check everything; write nothing. */
        public bool $dryRun = false,
        /** Stop after this many failed records. 0 = never stop for failures. */
        public int $maxFailures = 0,
        public int $batchSize = 100,
        public int $ledgerCeiling = 5_000_000,
    ) {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('The batch size must be at least 1.');
        }
    }
}
