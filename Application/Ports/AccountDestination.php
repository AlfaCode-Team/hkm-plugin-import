<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Ports;

use Plugins\Import\Domain\ImportedAccount;
use Plugins\Import\Domain\OnExisting;

interface AccountDestination
{
    /**
     * @param list<ImportedAccount> $batch
     * @return list<WriteResult> one per input, in order
     */
    public function write(array $batch, string $source, OnExisting $onExisting): array;

    public function describe(): string;
}
