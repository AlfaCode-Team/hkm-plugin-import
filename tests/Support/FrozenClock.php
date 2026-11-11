<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;

final class FrozenClock implements ClockPort
{
    public function __construct(private int $now = 1_800_000_000) {}

    public function now(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . $this->now));
    }

    public function timestamp(): int
    {
        return $this->now;
    }

    public function advance(int $seconds): void
    {
        $this->now += $seconds;
    }
}
