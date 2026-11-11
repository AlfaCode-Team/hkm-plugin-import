<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Support;

use Plugins\Import\Application\Ports\ImportSource;
use Plugins\Import\Domain\ImportRecord;
use Plugins\Import\Domain\SourcePath;

/** A source over a fixed list, optionally dying after N records. */
final class ArraySource implements ImportSource
{
    /** @param list<ImportRecord> $records */
    public function __construct(private readonly array $records, private readonly ?\Throwable $dieAfter = null) {}

    /** @param array<string, array<string,mixed>> $docs path => fields */
    public static function of(array $docs, ?\Throwable $dieAfter = null): self
    {
        $records = [];

        foreach ($docs as $path => $fields) {
            $records[] = new ImportRecord(SourcePath::fromString($path), $fields);
        }

        return new self($records, $dieAfter);
    }

    public function records(): iterable
    {
        foreach ($this->records as $r) {
            yield $r;
        }

        if ($this->dieAfter !== null) {
            throw $this->dieAfter;
        }
    }

    public function describe(): string
    {
        return 'array source';
    }
}
