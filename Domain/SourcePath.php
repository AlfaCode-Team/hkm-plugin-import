<?php

declare(strict_types=1);

namespace Plugins\Import\Domain;

/**
 * Where a record lives in its SOURCE, as an alternating
 * collection / document / collection / document… list of segments.
 *
 * An odd count names a collection, an even count names a document. That
 * parity is the whole model — it is how Firestore addresses everything, and a
 * relational table or a CSV file is the degenerate case of one collection with
 * no subcollections.
 *
 * Segments are kept DECODED and verbatim. Nothing here rewrites an id: any
 * rewriting belongs to {@see DestinationNaming}, where it passes through the
 * {@see IdLedger}.
 */
final readonly class SourcePath
{
    /** @param list<string> $segments */
    private function __construct(public array $segments) {}

    /** @param list<string> $segments */
    public static function of(array $segments): self
    {
        if ($segments === []) {
            throw new \InvalidArgumentException('A source path needs at least one segment.');
        }

        foreach ($segments as $segment) {
            if (!\is_string($segment) || $segment === '') {
                throw new \InvalidArgumentException('A source path segment must be a non-empty string.');
            }
        }

        return new self(array_values($segments));
    }

    /**
     * Parse `users/u1/orders/o1`. For a path that came from a server — where an
     * id may legitimately contain anything except `/` — build it with
     * {@see of()} from already-split segments instead.
     */
    public static function fromString(string $path): self
    {
        return self::of(explode('/', trim($path, '/')));
    }

    public function isDocument(): bool
    {
        return \count($this->segments) % 2 === 0;
    }

    public function isCollection(): bool
    {
        return !$this->isDocument();
    }

    /** The last segment: a document id for a document path. */
    public function id(): string
    {
        return $this->segments[array_key_last($this->segments)];
    }

    public function depth(): int
    {
        return intdiv(\count($this->segments), 2);
    }

    public function child(string $segment): self
    {
        return self::of([...$this->segments, $segment]);
    }

    /**
     * The collection this document sits in, as a path: `users/u1/orders/o1`
     * → `users/u1/orders`.
     */
    public function collectionPath(): self
    {
        return $this->isCollection() ? $this : new self(\array_slice($this->segments, 0, -1));
    }

    /**
     * The collection's SHAPE — `users/{id}/orders` — which is what two documents
     * in "the same collection" share regardless of which parent they hang off.
     * It is what the destination collection name is derived from, so it is
     * also what the collection-level collision check compares.
     */
    public function shape(): string
    {
        $parts = [];

        foreach ($this->collectionPath()->segments as $i => $segment) {
            $parts[] = $i % 2 === 0 ? $segment : '*';
        }

        return implode('/', $parts);
    }

    /** @return list<string> the collection names along the path, outermost first */
    public function collectionNames(): array
    {
        $names = [];

        foreach ($this->collectionPath()->segments as $i => $segment) {
            if ($i % 2 === 0) {
                $names[] = $segment;
            }
        }

        return $names;
    }

    /** @return list<string> the ids of every ancestor document plus, for a document, its own */
    public function documentIds(): array
    {
        $ids = [];

        foreach ($this->segments as $i => $segment) {
            if ($i % 2 === 1) {
                $ids[] = $segment;
            }
        }

        return $ids;
    }

    public function toString(): string
    {
        return implode('/', $this->segments);
    }

    public function __toString(): string
    {
        return $this->toString();
    }
}
