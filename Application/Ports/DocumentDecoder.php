<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Ports;

/**
 * Turns one document's stored field map into plain PHP values.
 *
 * It exists as a PORT so the application layer can decode a document without
 * importing the wire format that produced it. The Firestore adapter lives in
 * the sources directory, and a second store would bring its own.
 */
interface DocumentDecoder
{
    /**
     * @param array<string,mixed> $fields the stored representation
     * @return array<string,mixed> plain values
     * @throws \DomainException when a value cannot be represented at all —
     *         refused rather than skipped, because a skipped field is data
     *         that is gone and nothing downstream can tell it was there.
     */
    public function fields(array $fields, string $path = ''): array;
}
