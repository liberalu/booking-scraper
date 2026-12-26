<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Crawler\Discovery\QueryString;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QueryStringTest extends TestCase
{
    /**
     * @param array<string, string> $expected
     */
    #[DataProvider('urls')]
    public function testParse(string $url, array $expected): void
    {
        self::assertSame($expected, QueryString::parse($url));
    }

    /**
     * @return Iterator<string, array{string, array<string, string>}>
     */
    public static function urls(): Iterator
    {
        yield 'no query' => ['https://x.lt/a', []];
        yield 'empty query' => ['https://x.lt/a?', []];
        yield 'empty pairs are skipped' => ['https://x.lt/?&a=1&&b=2&', [
            'a' => '1',
            'b' => '2',
        ]];
        yield 'key without a value' => ['https://x.lt/?a&b=', [
            'a' => '',
            'b' => '',
        ]];
        yield 'only the first equals sign separates' => ['https://x.lt/?a=b=c=d', [
            'a' => 'b=c=d',
        ]];
        yield 'keys and values are decoded, dots survive' => ['https://x.lt/?f.auto%20rius=a+b%26c', [
            'f.auto rius' => 'a b&c',
        ]];
    }
}
