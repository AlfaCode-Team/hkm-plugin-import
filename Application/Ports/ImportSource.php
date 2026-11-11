<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Ports;

use Plugins\Import\Domain\ImportRecord;

/** Something that yields documents or rows, lazily, one at a time. */
interface ImportSource
{
    /**
     * Lazy on purpose: a source with ten million rows must not become a PHP
     * array. Implementations are generators.
     *
     * @return iterable<ImportRecord>
     */
    public function records(): iterable;

    /** A line safe to print: never a credential, token, key or connection password. */
    public function describe(): string;
}
