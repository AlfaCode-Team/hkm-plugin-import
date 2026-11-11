<?php

declare(strict_types=1);

namespace Plugins\Import\Domain;

/**
 * Turns a {@see SourcePath} into the (collection, id) a destination holds it
 * under.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * SUBCOLLECTIONS ARE FLATTENED, AND THAT IS WHERE IDS COLLIDE
 * ════════════════════════════════════════════════════════════════════════════
 *
 * `users/u1/orders/o1` and `users/u2/orders/o1` are two different orders that
 * share an id. A destination that holds `users/{id}/orders` as ONE flat collection
 * would key both as `o1` — the second silently replacing the first. So a
 * subcollection document's id is composed from every id on its path,
 * `u1:o1`, with `%`, `:` and `/` percent-escaped inside each part. That is
 * injective by construction: a different path cannot produce the same string.
 *
 * Root-collection documents keep their id exactly as the source has it.
 *
 * The collection name is the collection names joined with `$separator`, which
 * is NOT injective (`a__b` as a root collection versus `b` under `a`), and is
 * why the {@see IdLedger} is asked about collection names as well as ids.
 */
final readonly class DestinationNaming
{
    public const MAX_ID_BYTES = 1500;

    /** @param array<string,string> $collectionMap explicit source-collection → destination-collection renames */
    public function __construct(
        private IdPolicy $idPolicy = IdPolicy::Strict,
        private string $separator = '__',
        private array $collectionMap = [],
    ) {
        if ($separator === '' || str_contains($separator, '/')) {
            throw new \InvalidArgumentException('The subcollection separator must be non-empty and contain no "/".');
        }
    }

    /**
     * @return array{collection: string, id: string, shape: string}
     *
     * @throws UnaddressableTarget
     */
    public function target(SourcePath $path): array
    {
        if (!$path->isDocument()) {
            throw new \InvalidArgumentException('Only a document path has a destination id.');
        }

        $names = array_map(
            fn (string $n): string => $this->collectionMap[$n] ?? $n,
            $path->collectionNames(),
        );

        $collection = implode($this->separator, $names);
        $ids        = $path->documentIds();

        $id = \count($ids) === 1
            ? $ids[0]
            : implode(':', array_map(self::escapePart(...), $ids));

        return [
            'collection' => $collection,
            'id'         => $this->admit($id, $path),
            'shape'      => $path->shape(),
        ];
    }

    private function admit(string $id, SourcePath $path): string
    {
        $problem = self::problemWith($id);

        if ($problem === null) {
            return $id;
        }

        if ($this->idPolicy === IdPolicy::Strict) {
            throw new UnaddressableTarget(\sprintf(
                'Document id "%s" (%s) cannot be held by the destination: %s. Re-run with the '
                . '"rewrite" id policy to have it encoded reversibly, or fix it at the source; it '
                . 'is not being changed silently.',
                self::preview($id),
                $path->toString(),
                $problem,
            ));
        }

        $rewritten = 'x-' . bin2hex($id);

        if (self::problemWith($rewritten) !== null) {
            throw new UnaddressableTarget(\sprintf(
                'Document id %s (%s) is too long to encode: %s.',
                self::preview($id),
                $path->toString(),
                self::problemWith($rewritten),
            ));
        }

        return $rewritten;
    }

    /**
     * Why a destination would refuse this id, or null when it would not. The
     * union of what Firestore and MongoDB refuse, so an id that passes here
     * can be written to either.
     */
    public static function problemWith(string $id): ?string
    {
        return match (true) {
            $id === ''                                  => 'it is empty',
            str_contains($id, '/')                      => 'it contains "/"',
            $id === '.' || $id === '..'                 => 'it is "." or ".."',
            preg_match('/^__.*__$/', $id) === 1         => 'ids of the form __name__ are reserved',
            str_contains($id, "\0")                     => 'it contains a NUL byte',
            \strlen($id) > self::MAX_ID_BYTES           => 'it is longer than ' . self::MAX_ID_BYTES . ' bytes',
            default                                     => null,
        };
    }

    private static function escapePart(string $part): string
    {
        return strtr($part, ['%' => '%25', ':' => '%3A', '/' => '%2F']);
    }

    private static function preview(string $id): string
    {
        $safe = preg_replace('/[^\x20-\x7E]/', '?', $id) ?? '';

        return '"' . (\strlen($safe) > 48 ? substr($safe, 0, 45) . '...' : $safe) . '"';
    }
}
