<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Ports;

/** One record, already named, ready for a destination. */
final readonly class DestinationWrite
{
    /** @param array<string,mixed> $fields */
    public function __construct(
        public string $collection,
        public string $id,
        public array $fields,
        public string $origin,
    ) {}
}
