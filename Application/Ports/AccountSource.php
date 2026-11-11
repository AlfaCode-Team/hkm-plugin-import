<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Ports;

use Plugins\Import\Domain\ImportedAccount;

interface AccountSource
{
    /** @return iterable<ImportedAccount> */
    public function accounts(): iterable;

    /** A short, credential-free label naming where accounts come from, e.g. `firebase:my-project`. */
    public function label(): string;

    public function describe(): string;
}
