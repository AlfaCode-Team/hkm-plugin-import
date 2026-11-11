<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Sources;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException;
use Plugins\Import\Application\Ports\SupabaseReader;

/**
 * Walks one table by keyset, to exhaustion.
 *
 * The listing ends when a page comes back EMPTY — not when it comes back short.
 * For `LIMIT n` a short page does mean "no more", but the same inference is the
 * one that silently truncated Firestore imports, so it is not made anywhere in
 * this plugin; the cost is one extra, cheap, index-range query per table.
 */
final class KeysetRows
{
    private function __construct() {}

    /**
     * @return \Generator<int, array<string,mixed>>
     */
    public static function of(SupabaseReader $reader, string $schema, string $table, string $keyColumn, int $pageSize): \Generator
    {
        $after = null;

        while (true) {
            $rows = $reader->after($schema, $table, $keyColumn, $after, $pageSize);

            if ($rows === []) {
                return;
            }

            foreach ($rows as $row) {
                yield $row;
            }

            $last = $rows[array_key_last($rows)][$keyColumn] ?? null;

            if ($last === null) {
                throw new GatewayException(
                    \sprintf('A row of "%s.%s" has no value for its primary key "%s".', $schema, $table, $keyColumn),
                    layer: 'gateway.import.supabase',
                );
            }

            $next = (string) $last;

            if ($next === $after) {
                throw new GatewayException(
                    \sprintf('The keyset cursor on "%s.%s" did not advance past "%s"; stopping instead of looping.', $schema, $table, $next),
                    layer: 'gateway.import.supabase',
                );
            }

            $after = $next;
        }
    }
}
