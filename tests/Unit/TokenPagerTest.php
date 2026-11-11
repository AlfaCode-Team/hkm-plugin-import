<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Unit;

use PHPUnit\Framework\TestCase;
use Plugins\Import\Application\Pagination\PageTokenException;
use Plugins\Import\Application\Pagination\TokenPager;

/**
 * Failure mode 3: paginate strictly on nextPageToken. Never on a page's length,
 * never on an offset.
 */
final class TokenPagerTest extends TestCase
{
    /**
     * @param list<array{0: list<mixed>, 1: ?string}> $pages
     * @return array{items: list<mixed>, tokens: list<?string>}
     */
    private function drain(array $pages, int $max = 100): array
    {
        $tokens = [];
        $i      = 0;

        $items = iterator_to_array(TokenPager::items(function (?string $t) use (&$tokens, &$i, $pages): array {
            $tokens[] = $t;

            return $pages[$i++] ?? throw new \LogicException('asked for a page the server never offered');
        }, $max), false);

        return ['items' => $items, 'tokens' => $tokens];
    }

    /**
     * The Appwrite bug: `count($documents) < $batchSize` ends the listing. Page
     * size here is notionally 3, page one returns ONE document and a token —
     * every document after it is lost by a count-based importer.
     */
    public function test_a_short_page_with_a_token_is_not_the_end(): void
    {
        $r = $this->drain([
            [['a'], 't1'],           // short page, more to come
            [['b', 'c', 'd'], 't2'], // full page, more to come
            [['e'], null],
        ]);

        self::assertSame(['a', 'b', 'c', 'd', 'e'], $r['items']);
        self::assertSame([null, 't1', 't2'], $r['tokens']);
    }

    public function test_an_empty_page_with_a_token_is_not_the_end(): void
    {
        $r = $this->drain([[[], 't1'], [['x'], null]]);

        self::assertSame(['x'], $r['items']);
    }

    public function test_a_full_page_with_no_token_is_the_end(): void
    {
        $r = $this->drain([[['a', 'b', 'c'], null]]);

        self::assertSame(['a', 'b', 'c'], $r['items']);
        self::assertCount(1, $r['tokens'], 'no extra request after the server said there is no more');
    }

    public function test_an_empty_string_token_counts_as_no_token(): void
    {
        $r = $this->drain([[['a'], '']]);

        self::assertSame(['a'], $r['items']);
    }

    public function test_the_first_request_carries_no_token_and_each_later_one_carries_the_previous_response_token(): void
    {
        $r = $this->drain([[['a'], 'A'], [['b'], 'B'], [['c'], null]]);

        self::assertSame([null, 'A', 'B'], $r['tokens']);
    }

    public function test_a_repeated_token_is_an_error_not_an_infinite_loop(): void
    {
        $this->expectException(PageTokenException::class);
        $this->expectExceptionMessage('already returned');

        $this->drain([[['a'], 'same'], [['b'], 'same']]);
    }

    public function test_the_same_token_straight_back_is_an_error(): void
    {
        $this->expectException(PageTokenException::class);
        $this->drain([[['a'], 't'], [['b'], 't']]);
    }

    public function test_the_page_ceiling_stops_a_server_that_never_runs_out(): void
    {
        $this->expectException(PageTokenException::class);
        $this->expectExceptionMessage('IMPORT_MAX_PAGES');

        $n = 0;

        foreach (TokenPager::items(static function () use (&$n): array {
            return [[$n], 'tok' . ++$n];
        }, 5) as $_) {
        }
    }

    public function test_the_pager_has_no_page_size_parameter_so_it_cannot_compare_a_length(): void
    {
        $params = array_map(
            static fn (\ReflectionParameter $p): string => $p->getName(),
            (new \ReflectionMethod(TokenPager::class, 'items'))->getParameters(),
        );

        self::assertSame(['fetch', 'maxPages'], $params);
    }
}
