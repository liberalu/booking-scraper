<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Crawler\RoachContainer;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class RetryDelayTest extends TestCase
{
    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('retryAfterHeaders')]
    public function testRetryAfterSetsTheDelay(array $headers, int $min, int $max): void
    {
        $class = new ReflectionClass(RoachContainer::class);
        $delay = $class->getMethod('retryDelay')
            ->invoke($class->newInstanceWithoutConstructor(), 1, new Response(429, $headers));

        self::assertGreaterThanOrEqual($min, $delay);
        self::assertLessThanOrEqual($max, $delay);
    }

    /**
     * @return iterable<string, array{array<string, string>, int, int}>
     */
    public static function retryAfterHeaders(): iterable
    {
        yield 'absent' => [[], 500, 500];
        yield 'seconds' => [[
            'Retry-After' => '7',
        ], 7000, 7000];
        yield 'HTTP date' => [[
            'Retry-After' => gmdate('D, d M Y H:i:s \G\M\T', time() + 600),
        ], 500_000, 600_000];
        yield 'not a date' => [[
            'Retry-After' => 'soon',
        ], 500, 500];
    }
}
