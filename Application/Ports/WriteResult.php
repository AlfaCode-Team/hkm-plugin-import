<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Ports;

final readonly class WriteResult
{
    private function __construct(public WriteOutcome $outcome, public ?string $reason = null) {}

    public static function of(WriteOutcome $outcome, ?string $reason = null): self
    {
        return new self($outcome, $reason);
    }

    public static function refused(string $reason): self
    {
        return new self(WriteOutcome::Refused, $reason);
    }
}
