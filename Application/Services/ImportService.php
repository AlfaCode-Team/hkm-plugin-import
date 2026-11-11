<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Events\EventBus;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\LoggerPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use Plugins\Import\API\Contracts\ImportContract;
use Plugins\Import\API\IntegrationEvents\ImportCompletedIntegrationEvent;
use Plugins\Import\Application\Ports\DestinationWrite;
use Plugins\Import\Application\Ports\WriteOutcome;
use Plugins\Import\Application\Ports\WriteResult;
use Plugins\Import\Domain\IdCollisionException;
use Plugins\Import\Domain\IdLedger;
use Plugins\Import\Domain\ImportedAccount;
use Plugins\Import\Domain\ImportRecord;
use Plugins\Import\Domain\PasswordMaterial;
use Plugins\Import\Domain\ReservedFieldPolicy;
use Plugins\Import\Domain\SchemaViolation;
use Plugins\Import\Domain\UnaddressableTarget;

/**
 * Runs an import: read lazily, name, claim, batch, write, account for every record.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * WHY THIS IS NOT THE usual begin / collect / commit / dispatch SHAPE
 * ════════════════════════════════════════════════════════════════════════════
 *
 * The usual service owns a repository and one unit of work. This one owns
 * neither: it streams from a source into a destination, and the destination
 * decides what a unit of work is. A SQL destination wraps each BATCH in its own
 * transaction and rolls it back on failure; a document store has no
 * transaction on this port at all (DocumentStorePort deliberately omits one),
 * so there each record is its own unit. Wrapping the whole run in one
 * transaction would hold it open for hours and could not cover a store that
 * has none.
 *
 * There are no domain events to collect, so there is no collector to discard.
 * The one integration event is dispatched AFTER the run, outside any try
 * block, and never for a dry run.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * Every record read lands in exactly one bucket
 * ────────────────────────────────────────────────────────────────────────────
 *
 * {@see ImportReport::balanced()} is asserted by the tests on every scenario.
 * A record that vanishes from the accounting is how an importer reports
 * success over a partial copy.
 */
final class ImportService implements ImportContract
{
    public function __construct(
        private readonly Identity $identity,
        private readonly ClockPort $clock,
        private readonly ?EventBus $eventBus = null,
        private readonly ?LoggerPort $logger = null,
    ) {}

    public function import(ImportPlan $plan): ImportReport
    {
        $this->authorize();

        $report         = new ImportReport();
        $report->dryRun = $plan->dryRun;
        $ledger         = new IdLedger($plan->ledgerCeiling);
        $reserved       = $plan->destination->reservedFields();

        /** @var list<DestinationWrite> $batch */
        $batch    = [];
        $flushing = false;
        $pending  = null;

        try {
            foreach ($plan->source->records() as $record) {
                $report->read++;
                $origin  = $record->origin();
                $pending = $origin;

                if (!$record->exists && !$plan->materializeMissingParents) {
                    // Traversal of the subtree already happened in the source —
                    // this path is only a parent. Counted, never dropped.
                    $report->missingParents++;
                    $pending = null;

                    continue;
                }

                try {
                    if ($record->problem !== null) {
                        $report->fail($origin, 'refused', $record->problem);
                    } else {
                        $batch[] = $this->prepare($record, $plan, $ledger, $reserved);
                    }
                } catch (IdCollisionException $e) {
                    $report->fail($origin, 'collision', $e->getMessage());
                } catch (UnaddressableTarget | SchemaViolation $e) {
                    $report->fail($origin, 'refused', $e->getMessage());
                }

                $pending = null;

                if (\count($batch) >= $plan->batchSize) {
                    $flushing = true;
                    $this->flush($plan, $batch, $report);
                    $batch    = [];
                    $flushing = false;
                }

                if ($plan->maxFailures > 0 && $report->failed >= $plan->maxFailures) {
                    $report->aborted = \sprintf('stopped after %d failed records (--max-failures)', $report->failed);
                    break;
                }
            }

            $flushing = true;
            $this->flush($plan, $batch, $report);
            $batch    = [];
        } catch (\Throwable $e) {
            $this->abortRun(
                $e,
                array_map(static fn (DestinationWrite $w): string => $w->origin, $batch),
                $pending,
                $flushing,
                fn () => $this->flush($plan, $batch, $report),
                $report,
            );
        }

        $this->finish('records', $report);

        return $report;
    }

    public function importAccounts(AccountImportPlan $plan): ImportReport
    {
        $this->authorize();

        $report         = new ImportReport();
        $report->dryRun = $plan->dryRun;
        $ledger         = new IdLedger($plan->ledgerCeiling);
        $label          = $plan->source->label();

        /** @var list<ImportedAccount> $batch */
        $batch    = [];
        $flushing = false;
        $pending  = null;

        try {
            foreach ($plan->source->accounts() as $account) {
                $report->read++;
                $pending = $account->sourceId;

                try {
                    $ledger->claim($label . "\0" . $account->sourceId, $account->sourceId . '|' . ($account->email ?? ''));
                    $batch[] = $account;
                } catch (IdCollisionException $e) {
                    $report->fail($account->sourceId, 'collision', $e->getMessage());
                }

                $pending = null;

                if (\count($batch) >= $plan->batchSize) {
                    $flushing = true;
                    $this->flushAccounts($plan, $label, $batch, $report);
                    $batch    = [];
                    $flushing = false;
                }

                if ($plan->maxFailures > 0 && $report->failed >= $plan->maxFailures) {
                    $report->aborted = \sprintf('stopped after %d failed accounts (--max-failures)', $report->failed);
                    break;
                }
            }

            $flushing = true;
            $this->flushAccounts($plan, $label, $batch, $report);
            $batch    = [];
        } catch (\Throwable $e) {
            $this->abortRun(
                $e,
                array_map(static fn (ImportedAccount $a): string => $a->sourceId, $batch),
                $pending,
                $flushing,
                fn () => $this->flushAccounts($plan, $label, $batch, $report),
                $report,
            );
        }

        $this->finish('accounts', $report);

        return $report;
    }

    public function describe(): string
    {
        return 'data.import: sources firestore, firebase-auth, supabase, supabase-auth, csv, json; '
            . 'destinations DocumentStorePort and DatabasePort. No credentials are held by this service.';
    }

    // ── internals ──────────────────────────────────────────────────────────

    private function authorize(): void
    {
        if (!$this->identity->hasPermission('data:import')) {
            throw new ServiceException(
                'import.unauthorized',
                layer:   'service.import',
                context: ['userId' => $this->identity->userId],
            );
        }
    }

    /**
     * @param list<string> $reserved
     *
     * @throws IdCollisionException
     * @throws UnaddressableTarget
     */
    private function prepare(ImportRecord $record, ImportPlan $plan, IdLedger $ledger, array $reserved): DestinationWrite
    {
        $origin = $record->origin();
        $target = $plan->naming->target($record->path);

        // Claim BEFORE anything is written, so a collision is found while it can
        // still be reported and nothing has been merged.
        $ledger->claim('collection:' . $target['collection'], $target['shape']);
        $ledger->claim($target['collection'] . "\0" . $target['id'], $origin);

        $fields = $record->fields;

        foreach ($reserved as $name) {
            if (!\array_key_exists($name, $fields)) {
                continue;
            }

            if ($plan->reservedFields === ReservedFieldPolicy::Refuse) {
                throw new UnaddressableTarget(\sprintf(
                    'The document has a field named "%s", which the destination reserves for the document id. '
                    . 'Re-run with --reserved-fields=rename to keep it as "source_%s", or rename it at the source.',
                    $name,
                    $name,
                ));
            }

            $renamed = 'source_' . $name;

            if (\array_key_exists($renamed, $fields)) {
                throw new UnaddressableTarget(\sprintf(
                    'Renaming reserved field "%s" to "%s" would overwrite a field that already has that name.',
                    $name,
                    $renamed,
                ));
            }

            $fields[$renamed] = $fields[$name];
            unset($fields[$name]);
        }

        return new DestinationWrite($target['collection'], $target['id'], $fields, $origin);
    }

    /** @param list<DestinationWrite> $batch */
    private function flush(ImportPlan $plan, array $batch, ImportReport $report): void
    {
        if ($batch === []) {
            return;
        }

        if ($plan->dryRun) {
            foreach ($batch as $write) {
                $report->applyWrite(WriteOutcome::Written, $write->collection);
            }

            return;
        }

        $results = $plan->destination->write($batch, $plan->onExisting);

        if (\count($results) !== \count($batch)) {
            throw new \LogicException(\sprintf(
                'The destination returned %d results for a batch of %d. Records cannot be accounted for, so the run stops.',
                \count($results),
                \count($batch),
            ));
        }

        foreach ($results as $i => $result) {
            $this->apply($result, $batch[$i]->collection, $batch[$i]->origin, $report);
        }
    }

    /** @param list<ImportedAccount> $batch */
    private function flushAccounts(AccountImportPlan $plan, string $label, array $batch, ImportReport $report): void
    {
        if ($batch === []) {
            return;
        }

        foreach ($batch as $account) {
            if ($account->password === null) {
                $report->withoutPassword++;
            } elseif ($account->password->algorithm === PasswordMaterial::UNRECOGNISED) {
                $report->unrecognisedPasswords++;
            }
        }

        if ($plan->dryRun) {
            foreach ($batch as $_) {
                $report->applyWrite(WriteOutcome::Written, 'accounts');
            }

            return;
        }

        $results = $plan->destination->write($batch, $label, $plan->onExisting);

        if (\count($results) !== \count($batch)) {
            throw new \LogicException(\sprintf(
                'The destination returned %d results for a batch of %d accounts. They cannot be accounted for, so the run stops.',
                \count($results),
                \count($batch),
            ));
        }

        foreach ($results as $i => $result) {
            $this->apply($result, 'accounts', $batch[$i]->sourceId, $report);
        }
    }

    private function apply(WriteResult $result, string $collection, string $origin, ImportReport $report): void
    {
        match ($result->outcome) {
            WriteOutcome::Collision => $report->fail(
                $origin,
                'collision',
                $result->reason ?? 'The destination already holds this key and the run was not told it was its own.',
            ),
            WriteOutcome::Refused => $report->fail($origin, 'refused', $result->reason ?? 'refused by the destination'),
            default               => $report->applyWrite($result->outcome, $collection),
        };
    }

    /**
     * The run died. Account for everything in flight, then say why.
     *
     * Three kinds of record can be in flight, and each is resolved rather than
     * forgotten:
     *  - the one being prepared when the exception hit  → failed ("aborted")
     *  - the batch in hand, when the SOURCE died        → written, if the
     *    destination still accepts it: they were read and valid
     *  - the batch in hand, when the DESTINATION died   → failed ("aborted")
     *
     * @param list<string> $origins origins of the unwritten batch
     * @param callable():void $retryFlush
     */
    private function abortRun(
        \Throwable $e,
        array $origins,
        ?string $pending,
        bool $flushing,
        callable $retryFlush,
        ImportReport $report,
    ): void {
        $report->aborted = substr($e::class . ': ' . $e->getMessage(), 0, 500);

        if ($pending !== null) {
            $report->fail($pending, 'aborted', 'the run stopped while this record was being prepared');
        }

        $written = false;

        if (!$flushing && $origins !== []) {
            try {
                $retryFlush();
                $written = true;
            } catch (\Throwable) {
                // The destination is failing as well. They are failed below.
            }
        }

        if (!$written) {
            foreach ($origins as $origin) {
                $report->fail($origin, 'aborted', 'the run stopped before this record was written');
            }
        }

        $this->logger?->error('import.aborted', [
            'exception' => $e::class,
            'flushing'  => $flushing,
            'read'      => $report->read,
        ]);
    }

    private function finish(string $kind, ImportReport $report): void
    {
        $this->logger?->info('import.finished', [
            'kind'    => $kind,
            'read'    => $report->read,
            'written' => $report->written + $report->replaced,
            'failed'  => $report->failed,
            'aborted' => $report->aborted !== null,
            'dry_run' => $report->dryRun,
        ]);

        if ($report->dryRun) {
            return;
        }

        $this->eventBus?->dispatch(new ImportCompletedIntegrationEvent(
            kind:       $kind,
            read:       $report->read,
            written:    $report->written + $report->replaced,
            failed:     $report->failed,
            dryRun:     false,
            occurredAt: $this->clock->now()->format(\DateTimeInterface::RFC3339),
        ));
    }
}
