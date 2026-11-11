<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Pagination;

/**
 * Walks a token-paged listing, and decides it is finished in exactly ONE way:
 * the server stopped handing out a token.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * FAILURE MODE 3 — never count the page, never offset
 * ════════════════════════════════════════════════════════════════════════════
 *
 * Appwrite's Firestore importer ends a listing with
 * `if (count($result['documents']) < $batchSize) break;` BEFORE it looks at
 * `nextPageToken`. A server is entitled to return a short page and still have
 * more — Firestore does, when a page crosses an internal boundary — so every
 * document after the first short page is silently never read. The count says
 * "done", the token says "there is more", and only one of them is the
 * protocol.
 *
 * The same code paths must also never page by OFFSET: Firestore bills a read
 * for every document skipped, so page N costs N pages of reads and a large
 * collection is priced by how far the importer scrolled. A token is a position,
 * not a count, so it costs one page.
 *
 * Therefore this class has no `$pageSize` parameter at all. It cannot compare
 * a page's length to anything, because it is never told what to compare to.
 *
 * Two guards turn a misbehaving server into an error instead of an infinite
 * loop: a token seen twice, and a page ceiling.
 */
final class TokenPager
{
    private function __construct() {}

    /**
     * @param callable(?string): array{0: list<mixed>, 1: ?string} $fetch
     *        Receives the token for the NEXT page (null for the first) and
     *        returns [items, nextToken]. An empty or null nextToken ends the
     *        listing — and nothing else does.
     *
     * @return \Generator<int, mixed>
     *
     * @throws PageTokenException
     */
    public static function items(callable $fetch, int $maxPages = 1_000_000): \Generator
    {
        $token = null;
        $seen  = [];
        $pages = 0;

        do {
            if (++$pages > $maxPages) {
                throw new PageTokenException(\sprintf(
                    'A listing returned more than %d pages (IMPORT_MAX_PAGES). Stopping rather than '
                    . 'looping: either the collection is larger than the ceiling, or the server is '
                    . 'handing out tokens that never run out.',
                    $maxPages,
                ));
            }

            [$items, $next] = $fetch($token);

            yield from $items;

            if ($next === null || $next === '') {
                return;
            }

            if (isset($seen[$next]) || $next === $token) {
                throw new PageTokenException(
                    'A listing returned a page token it had already returned. Following it would '
                    . 'read the same page forever; the import stops here instead of repeating or '
                    . 'skipping documents.',
                );
            }

            $seen[$next] = true;
            $token       = $next;
        } while (true);
    }
}
