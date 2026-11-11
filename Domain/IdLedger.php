<?php

declare(strict_types=1);

namespace Plugins\Import\Domain;

/**
 * Who owns each destination key, for the whole run.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * WHY THIS EXISTS — failure mode 4
 * ════════════════════════════════════════════════════════════════════════════
 *
 * Any importer that changes an id — a sanitised character, a flattened
 * subcollection path, a lower-cased name — has a bijection to prove, and the
 * proof is almost never written down. Appwrite's Firestore importer rewrites
 * bucket ids with a sanitiser and does not check that two different inputs
 * can land on one output. When they do, the second record silently OVERWRITES
 * or MERGES into the first, and the report says "2 imported".
 *
 * So no key reaches a destination without being CLAIMED here first, and a
 * claim by a different origin throws. The same origin claiming twice is not a
 * collision (a record seen again is the same record).
 *
 * ────────────────────────────────────────────────────────────────────────────
 * It stores a digest of each origin, not the origin
 * ────────────────────────────────────────────────────────────────────────────
 *
 * A ten-million-document import would otherwise hold twenty million long
 * strings. Keys are the 16 raw bytes of md5(destination) and values the first
 * 8 bytes of sha1(origin) as an integer. The residual risk is two DIFFERENT
 * origins sharing a 64-bit digest for the same destination — about 2^-64 per
 * collision pair, far below the chance of the disk lying. A hard ceiling makes
 * the ledger fail loud rather than exhaust memory in the middle of a run.
 */
final class IdLedger
{
    /** @var array<string,int> */
    private array $claims = [];

    public function __construct(private readonly int $ceiling = 5_000_000) {}

    /**
     * @throws IdCollisionException  a different origin already owns it
     * @throws \OverflowException    the ledger is full
     */
    public function claim(string $destination, string $origin): void
    {
        $key   = md5($destination, true);
        $owner = self::digest($origin);

        if (isset($this->claims[$key])) {
            if ($this->claims[$key] !== $owner) {
                throw new IdCollisionException($destination, '(an earlier record)', $origin);
            }

            return;
        }

        if (\count($this->claims) >= $this->ceiling) {
            throw new \OverflowException(\sprintf(
                'The id ledger holds %d claims, which is its ceiling (IMPORT_LEDGER_MAX). Continuing '
                . 'without it would mean importing with no collision check, so the run stops instead. '
                . 'Raise the ceiling, or import the collections in separate runs.',
                $this->ceiling,
            ));
        }

        $this->claims[$key] = $owner;
    }

    public function size(): int
    {
        return \count($this->claims);
    }

    private static function digest(string $origin): int
    {
        /** @var array{1:int} $unpacked */
        $unpacked = unpack('q', substr(sha1($origin, true), 0, 8));

        return $unpacked[1];
    }
}
