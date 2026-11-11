<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Support;

use Plugins\Import\Application\Ports\AccountSource;
use Plugins\Import\Application\Ports\ImportSource;

/** Fails the test if anything so much as starts reading it. */
final class NeverIterated implements ImportSource, AccountSource
{
    public bool $started = false;

    public function records(): iterable
    {
        $this->started = true;

        yield from [];
    }

    public function accounts(): iterable
    {
        $this->started = true;

        yield from [];
    }

    public function label(): string
    {
        return 'never';
    }

    public function describe(): string
    {
        return 'never iterated';
    }
}
