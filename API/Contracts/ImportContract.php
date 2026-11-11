<?php

declare(strict_types=1);

namespace Plugins\Import\API\Contracts;

use Plugins\Import\Application\Services\AccountImportPlan;
use Plugins\Import\Application\Services\ImportPlan;
use Plugins\Import\Application\Services\ImportReport;

/**
 * The only surface other modules may use.
 *
 * Both methods require the `data:import` permission (or `*`), checked before
 * anything is read. There is no route to either: importing is something an
 * operator runs, and the application decides who that is.
 */
interface ImportContract
{
    /** Import documents or rows. @throws \AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException when not permitted */
    public function import(ImportPlan $plan): ImportReport;

    /** Import login accounts, preserving each foreign password hash. */
    public function importAccounts(AccountImportPlan $plan): ImportReport;

    /** Credential-free summary of what this build can read from and write to. */
    public function describe(): string;
}
