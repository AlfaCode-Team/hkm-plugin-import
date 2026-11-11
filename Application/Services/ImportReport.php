<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Services;

use Plugins\Import\Application\Ports\WriteOutcome;

/**
 * What a run did — counts first, then the first failures with their reasons.
 *
 * Every record read is accounted for in exactly one bucket, so
 * `read === written + replaced + skipped + missingParents + failed`
 * ({@see balanced()}). A report that does not balance means the service lost
 * a record, and is itself a defect.
 *
 * It carries no field values, no password material and no source credentials:
 * only paths, ids and reasons.
 */
final class ImportReport
{
    public const MAX_FAILURES_KEPT = 100;

    public int $read            = 0;
    public int $written         = 0;
    public int $replaced        = 0;
    public int $skipped         = 0;
    /** Parent paths with no document of their own: traversed, deliberately not written. */
    public int $missingParents  = 0;
    public int $collisions      = 0;
    public int $refused         = 0;
    public int $failed          = 0;
    /** Passwords whose stored string no scheme claimed (accounts only). */
    public int $unrecognisedPasswords = 0;
    public int $withoutPassword = 0;
    public bool $dryRun         = false;
    public ?string $aborted     = null;
    public int $failuresDropped = 0;

    /** @var array<string,int> destination collection => records written or replaced */
    public array $perCollection = [];

    /** @var list<array{origin:string, kind:string, reason:string}> */
    public array $failures = [];

    public function fail(string $origin, string $kind, string $reason): void
    {
        $this->failed++;

        match ($kind) {
            'collision' => $this->collisions++,
            'refused'   => $this->refused++,
            default     => null,
        };

        if (\count($this->failures) < self::MAX_FAILURES_KEPT) {
            $this->failures[] = ['origin' => $origin, 'kind' => $kind, 'reason' => $reason];
        } else {
            $this->failuresDropped++;
        }
    }

    public function applyWrite(WriteOutcome $outcome, string $collection): void
    {
        match ($outcome) {
            WriteOutcome::Written  => $this->written++,
            WriteOutcome::Replaced => $this->replaced++,
            WriteOutcome::Skipped  => $this->skipped++,
            default                => null,
        };

        if ($outcome === WriteOutcome::Written || $outcome === WriteOutcome::Replaced) {
            $this->perCollection[$collection] = ($this->perCollection[$collection] ?? 0) + 1;
        }
    }

    public function balanced(): bool
    {
        return $this->read === $this->written + $this->replaced + $this->skipped + $this->missingParents + $this->failed;
    }

    public function succeeded(): bool
    {
        return $this->aborted === null && $this->failed === 0;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'read'                   => $this->read,
            'written'                => $this->written,
            'replaced'               => $this->replaced,
            'skipped'                => $this->skipped,
            'missing_parents'        => $this->missingParents,
            'collisions'             => $this->collisions,
            'refused'                => $this->refused,
            'failed'                 => $this->failed,
            'unrecognised_passwords' => $this->unrecognisedPasswords,
            'without_password'       => $this->withoutPassword,
            'dry_run'                => $this->dryRun,
            'aborted'                => $this->aborted,
            'balanced'               => $this->balanced(),
            'per_collection'         => $this->perCollection,
            'failures'               => $this->failures,
            'failures_dropped'       => $this->failuresDropped,
        ];
    }
}
