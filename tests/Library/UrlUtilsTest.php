<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Support\UrlUtils;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UrlUtilsTest extends TestCase
{
    #[DataProvider('urls')]
    public function testNormalize(string $url, string $expected): void
    {
        self::assertSame($expected, UrlUtils::normalize($url));
    }

    /**
     * @return Iterator<string, array{string, string}>
     */
    public static function urls(): Iterator
    {
        yield 'value containing equals signs' => ['https://x.lt/a?q=b=c=d', 'https://x.lt/a?q=b%3Dc%3Dd'];
        yield 'key without a value' => ['https://x.lt/a?q', 'https://x.lt/a?q='];
        yield 'empty pairs are skipped' => ['https://x.lt/a?&b=1&&c=2&', 'https://x.lt/a?b=1&c=2'];
        yield 'empty query' => ['https://x.lt/a?', 'https://x.lt/a'];
        yield 'only tracking parameters' => ['https://x.lt/a?utm_source=n&fbclid=1', 'https://x.lt/a'];
        yield 'repeated slashes' => ['https://x.lt//a///b//', 'https://x.lt/a/b'];
        yield 'no scheme' => ['//X.lt/a', '//x.lt/a'];
        yield 'no authority' => ['mailto:info@x.lt', 'mailto:info@x.lt'];
        yield 'empty authority' => ['file:///a/b', 'file:/a/b'];
        yield 'path only' => ['/a/b/', '/a/b'];
    }
}
