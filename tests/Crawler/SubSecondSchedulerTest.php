<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Crawler\Scheduling\SubSecondClock;
use App\Crawler\Scheduling\SubSecondRequestScheduler;
use Generator;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RoachPHP\Http\Request;
use RoachPHP\Http\Response;
use RoachPHP\Scheduling\ArrayRequestScheduler;
use RoachPHP\Scheduling\Timing\SystemClock;

final class SubSecondSchedulerTest extends TestCase
{
    public static function delays(): Iterator
    {
        yield 'vaga 0.2s' => [0.2, 4];
        yield 'ibiblioteka 0.1s' => [0.1, 4];
        yield 'almalittera 0.3s' => [0.3, 2];
    }

    #[DataProvider('delays')]
    public function testPacesInFractionalSeconds(float $delay, int $waits): void
    {
        $scheduler = new SubSecondRequestScheduler(new SubSecondClock());
        $scheduler->setDelaySeconds($delay);
        for ($i = 0; $i <= $waits; $i++) {
            $scheduler->schedule($this->request("https://example.test/{$i}"));
        }

        $started = microtime(true);

        for ($i = 0; $i <= $waits; $i++) {
            $scheduler->nextRequests(1);
        }
        $elapsed = microtime(true) - $started;

        $expected = $delay * $waits;
        self::assertGreaterThanOrEqual($expected * 0.85, $elapsed);

        self::assertLessThan($expected + 0.5, $elapsed);
    }

    public function testRoachSchedulerTruncatesSubSecondDelayToZero(): void
    {

        $scheduler = new ArrayRequestScheduler(new SystemClock());
        $scheduler->setDelay((int) 0.2);

        for ($i = 0; $i < 5; $i++) {
            $scheduler->schedule($this->request("https://example.test/{$i}"));
        }

        $started = microtime(true);
        for ($i = 0; $i < 5; $i++) {
            $scheduler->nextRequests(1);
        }

        self::assertLessThan(0.05, microtime(true) - $started);
    }

    public function testSpiderIntDoesNotClobberConfiguredFloat(): void
    {
        $scheduler = new SubSecondRequestScheduler(new SubSecondClock());
        $scheduler->setDelaySeconds(0.2);

        $scheduler->setDelay(1);

        self::assertSame(0.2, $scheduler->delaySeconds());
    }

    public function testFallsBackToIntDelayWhenNoFloatConfigured(): void
    {
        $scheduler = new SubSecondRequestScheduler(new SubSecondClock());
        $scheduler->setDelay(2);

        self::assertSame(2.0, $scheduler->delaySeconds());
    }

    private function request(string $url): Request
    {
        return new Request('GET', $url, static fn (Response $r): Generator => yield from []);
    }
}
