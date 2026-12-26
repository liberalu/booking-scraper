<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Crawler\Discovery\GraphQlUrls;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GraphQlUrlsTest extends TestCase
{
    /**
     * @param array{page: int, page_size: int, subdivision_depth: int} $expected
     */
    #[DataProvider('pageUrls')]
    public function testParsePageUrl(string $url, array $expected): void
    {
        self::assertSame($expected, GraphQlUrls::parsePageUrl($url));
    }

    /**
     * @return Iterator<string, array{string, array{page: int, page_size: int, subdivision_depth: int}}>
     */
    public static function pageUrls(): Iterator
    {
        yield 'no query at all' => ['https://x.lt/graphql', [
            'page' => 0,
            'page_size' => 0,
            'subdivision_depth' => 0,
        ]];
        yield 'markers without a number' => ['https://x.lt/graphql?query=pageSize:$size,currentPage:', [
            'page' => 0,
            'page_size' => 0,
            'subdivision_depth' => 0,
        ]];
        yield 'number at the very end' => ['https://x.lt/graphql?_sub=2&query=pageSize:50,currentPage:12', [
            'page' => 12,
            'page_size' => 50,
            'subdivision_depth' => 2,
        ]];
    }

    public function testAnUndividedPageCarriesNoSubdivisionMarker(): void
    {
        $plain = GraphQlUrls::buildPageUrl('https://x.lt', ['1'], 50, 3);

        self::assertSame(GraphQlUrls::buildPageUrl('https://x.lt', ['1'], 50, 3, 0), $plain);
        self::assertSame($plain . '&_sub=1', GraphQlUrls::buildPageUrl('https://x.lt', ['1'], 50, 3, 1));
    }
}
