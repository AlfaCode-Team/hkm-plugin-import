<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Services;

use Plugins\Import\Application\Ports\AccountDestination;
use Plugins\Import\Application\Ports\AccountSource;
use Plugins\Import\Domain\OnExisting;

final readonly class AccountImportPlan
{
    public function __construct(
        public AccountSource $source,
        public AccountDestination $destination,
        public OnExisting $onExisting = OnExisting::Fail,
        public bool $dryRun = false,
        public int $maxFailures = 0,
        public int $batchSize = 100,
        public int $ledgerCeiling = 5_000_000,
    ) {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('The batch size must be at least 1.');
        }
    }
}
