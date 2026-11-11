<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Cli;

use AlfacodeTeam\PhpIoCli\AbstractCommand;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use Plugins\Import\API\Contracts\ImportContract;
use Plugins\Import\Application\Services\AccountImportPlan;
use Plugins\Import\Application\Services\ImportPlan;
use Plugins\Import\Application\Services\ImportReport;
use Plugins\Import\Application\Services\ImportService;
use Plugins\Import\Domain\DestinationNaming;
use Plugins\Import\Domain\IdPolicy;
use Plugins\Import\Domain\OnExisting;
use Plugins\Import\Domain\ReservedFieldPolicy;
use Plugins\Import\Infrastructure\Support\ImportAssembler;
use Plugins\Import\Infrastructure\Support\ImportEnvironment;
use Plugins\Import\Infrastructure\Support\Messages;

/**
 * `import:run <source> --to=documents|sql [options]`
 *
 * The CLI is the only surface this plugin has, and it has no routes. A process
 * able to run `hkm cli` already holds the project's `.env`, so it is treated as
 * the operator and given the `data:import` permission explicitly, below. The
 * service still performs its own permission check, so the same code reached
 * from an application with a real Identity is gated by that identity.
 *
 * Credentials are never options. They are read from the environment by
 * {@see \Plugins\Import\Infrastructure\Config\ImportConfig}.
 */
final class ImportRunCommand extends AbstractCommand
{
    /** @param \Closure(ImportEnvironment): ImportContract|null $serviceFor test seam */
    public function __construct(
        private readonly ImportEnvironment $env,
        private readonly Messages $messages = new Messages(),
        private readonly ?\Closure $serviceFor = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $m = $this->messages;

        $this->name        = 'import:run';
        $this->description = $m->get('run.description');

        $this->addArgument('source', $m->get('arg.source'), true);

        $this->addOption('to', '', 'documents | sql', true);
        $this->addOption('file', '', 'csv/json: the file to read', true);
        $this->addOption('collection', '', 'csv/json: destination collection or table name', true);
        $this->addOption('id-column', '', 'csv: header that holds the id', true);
        $this->addOption('line-ids', '', 'csv: use row numbers as ids (explicit opt-in)');
        $this->addOption('id-field', '', 'json: field that holds the id (default id)', true);
        $this->addOption('format', '', 'json: array | ndjson', true);
        $this->addOption('delimiter', '', 'csv: one-byte delimiter (default ,)', true);
        $this->addOption('schema', '', 'a declared schema file (JSON). Required for --to=sql, and for typed CSV', true);
        $this->addOption('untyped', '', 'csv: carry every cell as the string it is');
        $this->addOption('tables', '', 'supabase: comma-separated tables to read', true);
        $this->addOption('collections', '', 'firestore: comma-separated ROOT collections (default: all)', true);
        $this->addOption('bytes', '', 'firestore: refuse | base64 (how to carry a bytes field)', true);
        $this->addOption('on-existing', '', 'fail | skip | replace (default fail)', true);
        $this->addOption('id-policy', '', 'strict | rewrite (default strict)', true);
        $this->addOption('reserved-fields', '', 'refuse | rename (default refuse)', true);
        $this->addOption('collection-map', '', 'rename root collections: from:to,from:to', true);
        $this->addOption('separator', '', 'joins subcollection names (default __)', true);
        $this->addOption('materialize-missing-parents', '', 'write parent-only paths as empty documents');
        $this->addOption('dry-run', '', 'read, name and collision-check; write nothing');
        $this->addOption('max-failures', '', 'stop after this many failed records', true);
        $this->addOption('batch-size', '', 'records per write batch', true);
        $this->addOption('page-size', '', 'records per page requested from the source', true);
        $this->addOption('json', '', 'print the report as JSON');
    }

    protected function handle(): int
    {
        $m      = $this->messages;
        $source = (string) $this->argument('source', '');
        $json   = $this->hasOption('json');

        if (!\in_array($source, [...ImportAssembler::RECORD_SOURCES, ...ImportAssembler::ACCOUNT_SOURCES], true)) {
            $this->error($m->get('unknown_source', [
                'source'  => $source,
                'choices' => implode(', ', [...ImportAssembler::RECORD_SOURCES, ...ImportAssembler::ACCOUNT_SOURCES]),
            ]));

            return self::INVALID;
        }

        $to = (string) $this->option('to', '');

        if (!\in_array($to, ['documents', 'sql'], true)) {
            $this->error($m->get('need_to'));

            return self::INVALID;
        }

        $enums = $this->enums();

        if ($enums === null) {
            return self::INVALID;
        }

        [$onExisting, $idPolicy, $reserved] = $enums;

        $opts      = $this->optionBag();
        $assembler = new ImportAssembler($this->env);
        $dry       = $this->hasOption('dry-run');
        $batch     = max(1, (int) $this->option('batch-size', $this->env->config->batchSize));
        $maxFail   = max(0, (int) $this->option('max-failures', 0));
        $service   = $this->serviceFor !== null
            ? ($this->serviceFor)($this->env)
            : new ImportService($this->operator(), $this->env->clock());

        if ($dry && !$json) {
            $this->warning($m->get('dry_run_banner'));
        }

        if (ImportAssembler::isAccountSource($source)) {
            $src  = $assembler->accounts($source, $opts);
            $dest = $assembler->accountDestination($to, $opts);

            $this->announce($json, $src->describe(), $dest->describe());

            $report = $service->importAccounts(new AccountImportPlan(
                source:        $src,
                destination:   $dest,
                onExisting:    $onExisting,
                dryRun:        $dry,
                maxFailures:   $maxFail,
                batchSize:     $batch,
                ledgerCeiling: $this->env->config->ledgerMax,
            ));
        } else {
            $src  = $assembler->records($source, $opts);
            $dest = $assembler->destination($to, $opts);

            $this->announce($json, $src->describe(), $dest->describe());

            $report = $service->import(new ImportPlan(
                source:                    $src,
                destination:               $dest,
                naming:                    new DestinationNaming(
                    $idPolicy,
                    (string) $this->option('separator', '__'),
                    self::pairs((string) $this->option('collection-map', '')),
                ),
                onExisting:                $onExisting,
                reservedFields:            $reserved,
                materializeMissingParents: $this->hasOption('materialize-missing-parents'),
                dryRun:                    $dry,
                maxFailures:               $maxFail,
                batchSize:                 $batch,
                ledgerCeiling:             $this->env->config->ledgerMax,
            ));
        }

        return $this->present($report, $source, $json);
    }

    // ── presentation ───────────────────────────────────────────────────────

    private function announce(bool $json, string $source, string $destination): void
    {
        if (!$json) {
            $this->info($this->messages->get('running', ['source' => $source, 'destination' => $destination]));
        }
    }

    private function present(ImportReport $r, string $source, bool $json): int
    {
        if ($json) {
            // Straight to stdout: the IO helpers wrap text in ANSI colour, and a
            // report meant for `jq` must be bare JSON. (The table renderer
            // writes to stdout directly for the same reason.)
            echo json_encode($r->toArray(), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), \PHP_EOL;

            return $r->succeeded() ? self::SUCCESS : self::FAILURE;
        }

        $m = $this->messages;
        $this->section($m->get('report.title'));

        $rows = [
            [$m->get('report.read'), (string) $r->read],
            [$m->get('report.written'), (string) $r->written],
            [$m->get('report.replaced'), (string) $r->replaced],
            [$m->get('report.skipped'), (string) $r->skipped],
            [$m->get('report.missing_parents'), (string) $r->missingParents],
            [$m->get('report.collisions'), (string) $r->collisions],
            [$m->get('report.refused'), (string) $r->refused],
            [$m->get('report.failed'), (string) $r->failed],
        ];

        if (ImportAssembler::isAccountSource($source)) {
            $rows[] = [$m->get('report.unrecognised'), (string) $r->unrecognisedPasswords];
            $rows[] = [$m->get('report.without_password'), (string) $r->withoutPassword];
        }

        $rows[] = [$m->get('report.balanced'), $r->balanced() ? $m->get('report.yes') : $m->get('report.no')];

        $this->table()->headers(['', ''])->rows($rows)->render();

        foreach ($r->perCollection as $collection => $count) {
            $this->muted(\sprintf('  %s: %d', $collection, $count));
        }

        if ($r->failures !== []) {
            $this->section($m->get('failures.title'));

            foreach (\array_slice($r->failures, 0, 20) as $f) {
                $this->warning(\sprintf('[%s] %s: %s', $f['kind'], $f['origin'], $f['reason']));
            }

            $more = \count($r->failures) - 20 + $r->failuresDropped;

            if ($more > 0) {
                $this->muted($m->get('failures.more', ['count' => $more]));
            }
        }

        if ($r->unrecognisedPasswords > 0) {
            $this->warning($m->get('unrecognised_warning', ['count' => $r->unrecognisedPasswords]));
        }

        if ($source === 'firebase-auth' && !$r->dryRun) {
            $this->info($m->get('firebase_secrets'));
        }

        if ($r->aborted !== null) {
            $this->error($m->get('aborted', ['reason' => $r->aborted]));
        }

        if ($r->succeeded()) {
            $this->success($m->get('done_ok'));

            return self::SUCCESS;
        }

        $this->error($m->get('done_failed', ['count' => $r->failed]));

        return self::FAILURE;
    }

    // ── option parsing ─────────────────────────────────────────────────────

    /** @return array{0: OnExisting, 1: IdPolicy, 2: ReservedFieldPolicy}|null */
    private function enums(): ?array
    {
        $m = $this->messages;

        $onExisting = OnExisting::tryFrom((string) $this->option('on-existing', 'fail'));
        $idPolicy   = IdPolicy::tryFrom((string) $this->option('id-policy', 'strict'));
        $reserved   = ReservedFieldPolicy::tryFrom((string) $this->option('reserved-fields', 'refuse'));

        foreach ([
            ['on-existing', $onExisting, OnExisting::cases()],
            ['id-policy', $idPolicy, IdPolicy::cases()],
            ['reserved-fields', $reserved, ReservedFieldPolicy::cases()],
        ] as [$name, $value, $cases]) {
            if ($value === null) {
                $this->error($m->get('bad_option', [
                    'option'  => $name,
                    'value'   => (string) $this->option($name, ''),
                    'choices' => implode(', ', array_map(static fn (\BackedEnum $c): string => (string) $c->value, $cases)),
                ]));

                return null;
            }
        }

        return [$onExisting, $idPolicy, $reserved];
    }

    /** @return array<string,mixed> */
    private function optionBag(): array
    {
        $bag = [];

        foreach (['file', 'collection', 'id-column', 'id-field', 'format', 'delimiter', 'schema', 'tables', 'collections', 'bytes', 'page-size'] as $name) {
            $value = $this->option($name);

            if ($value !== null && $value !== false && $value !== '') {
                $bag[$name] = $value;
            }
        }

        foreach (['line-ids', 'untyped'] as $flag) {
            $bag[$flag] = $this->hasOption($flag);
        }

        return $bag;
    }

    /** @return array<string,string> */
    private static function pairs(string $spec): array
    {
        $out = [];

        foreach (ImportAssembler::csvList($spec) as $pair) {
            [$from, $to] = array_pad(explode(':', $pair, 2), 2, '');

            if ($from === '' || $to === '') {
                throw new \InvalidArgumentException('--collection-map entries look like from:to.');
            }

            $out[$from] = $to;
        }

        return $out;
    }

    private function operator(): Identity
    {
        return new Identity(
            userId:      'cli:operator',
            tenantId:    '',
            roles:       ['operator'],
            permissions: ['data:import'],
            tokenType:   'cli',
        );
    }
}
