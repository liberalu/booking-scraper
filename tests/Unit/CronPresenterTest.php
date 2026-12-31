<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\CronPresenter;
use App\Support\CronTimetable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CronPresenterTest extends TestCase
{
    /**
     * @return iterable<string, array{float|null, string}>
     */
    public static function durations(): iterable
    {
        yield 'unknown' => [null, '—'];
        yield 'seconds' => [59.9, '59s'];
        yield 'whole minutes' => [120.0, '2m'];
        yield 'minutes and seconds' => [125.0, '2m 5s'];
        yield 'just under two hours' => [7199.0, '1h 59m'];
        yield 'just over an hour' => [3600.0, '1h'];
        yield 'whole hours' => [7205.0, '2h'];
        yield 'hours and minutes' => [7265.0, '2h 1m'];
    }

    #[DataProvider('durations')]
    public function testDurationsLeaveOutZeroUnits(?float $seconds, string $expected): void
    {
        self::assertSame($expected, CronPresenter::duration($seconds));
    }

    public function testCountdownIsInWholeMinutes(): void
    {
        $now = Date::parse('2026-12-24 10:00:00', 'UTC');

        self::assertSame('—', CronPresenter::countdown(null, $now));
        self::assertSame('in < 1m', CronPresenter::countdown($now->copy()->addSeconds(59), $now));
        self::assertSame('in 1m', CronPresenter::countdown($now->copy()->addSeconds(60), $now));
        self::assertSame('in 2m', CronPresenter::countdown($now->copy()->addSeconds(125), $now));
        self::assertSame('in 1h 1m', CronPresenter::countdown($now->copy()->addSeconds(3661), $now));
    }

    public function testFiringsAreDatedInVilniusTime(): void
    {
        $now = Date::parse('2026-12-24 21:30:00', 'UTC');
        $firings = array_map(
            static fn (Carbon $at): array => CronPresenter::firing($at, $now),
            CronTimetable::upcoming('45 21,22 * * *', $now, 4),
        );

        self::assertSame(['23:45', '00:45', '23:45', '00:45'], array_column($firings, 'at'));
        self::assertSame(['today', 'tomorrow', 'tomorrow', '26 Dec'], array_column($firings, 'date'));
        self::assertSame('in 15m', $firings[0]['when']);
    }

    public function testAnInvalidExpressionNeverFires(): void
    {
        $now = Date::parse('2026-12-24 21:30:00', 'UTC');

        self::assertNotInstanceOf(Carbon::class, CronTimetable::next('not a cron line', $now));
        self::assertSame([], CronTimetable::upcoming('not a cron line', $now, 5));
    }
}
