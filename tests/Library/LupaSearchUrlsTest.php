<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Crawler\Discovery\LupaSearchUrls;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LupaSearchUrlsTest extends TestCase
{
    private const string SORT = '"sort":[{"in_stock":"desc"},{"in_store_only":"desc"},{"profit":"desc"},{"sku":"desc"}]';

    public function testOffsetsDefaultToTheFirstPageOfFortyTwo(): void
    {
        self::assertSame([0, 42], LupaSearchUrls::parseOffsets('https://api.lt/q'));
        self::assertSame([84, 21], LupaSearchUrls::parseOffsets('https://api.lt/q?limit=21&offset=84'));
    }

    #[DataProvider('advancedUrls')]
    public function testAdvance(string $url, string $expected): void
    {
        self::assertSame($expected, LupaSearchUrls::advance($url, 84));
    }

    /**
     * @return Iterator<string, array{string, string}>
     */
    public static function advancedUrls(): Iterator
    {
        yield 'paging parameters come first in a fixed order' => [
            'http://api.lt:8080/q?f.leidykla=X&category_ids=1&limit=42&offset=0#top',
            'http://api.lt:8080/q?offset=84&limit=42&category_ids=1&f.leidykla=X#top',
        ];
        yield 'absent parameters are not invented' => ['https://api.lt/q', 'https://api.lt/q?offset=84'];
    }

    #[DataProvider('requestBodies')]
    public function testPostRequestBody(string $url, string $expected): void
    {
        self::assertSame($expected, LupaSearchUrls::postRequest($url)['body']);
    }

    /**
     * @return Iterator<string, array{string, string}>
     */
    public static function requestBodies(): Iterator
    {
        yield 'defaults' => [
            'https://api.lt/q',
            '{"searchText":"","offset":0,"limit":42,' . self::SORT . ',"filters":{"category_ids":[]}}',
        ];
        yield 'empty list entries are dropped' => [
            'https://api.lt/q?offset=42&limit=21&category_ids=,1,,2&f.leidykla=,A,,B&f.autorius=,',
            '{"searchText":"","offset":42,"limit":21,' . self::SORT
                . ',"filters":{"category_ids":["1","2"],"leidykla":["A","B"]}}',
        ];
        yield 'letters and slashes are sent verbatim' => [
            'https://api.lt/q?7=x&category_ids=1&f.leidykla=%C5%BDara/%C5%A0viesa',
            '{"searchText":"","offset":0,"limit":42,' . self::SORT
                . ',"filters":{"category_ids":["1"],"leidykla":["Žara/Šviesa"]}}',
        ];
    }
}
