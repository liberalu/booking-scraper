<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ScrapeRun;
use Illuminate\Support\Carbon;

final class CronPresenter
{
    public const string RESULT_OK = 'ok';
    public const string RESULT_FAIL = 'fail';
    private const string DISPLAY_TIMEZONE = 'Europe/Vilnius';

    public static function result(ScrapeRun $run): string
    {
        return $run->isCompleted() ? self::RESULT_OK : self::RESULT_FAIL;
    }

    /**
     * Unlike RunPresenter::duration(), leaves out a zero second unit: "2h", not "2h 0m".
     */
    public static function duration(?float $seconds): string
    {
        if ($seconds === null) {
            return RunPresenter::NOTHING;
        }
        $total = (int) $seconds;
        $s = $total % 60;
        $m = intdiv($total, 60) % 60;
        $h = intdiv($total, 3600);

        return match (true) {
            $h > 0 => $m > 0 ? "{$h}h {$m}m" : "{$h}h",
            $m > 0 => $s > 0 ? "{$m}m {$s}s" : "{$m}m",
            default => "{$s}s",
        };
    }

    public static function countdown(?Carbon $at, Carbon $now): string
    {
        if (!$at instanceof Carbon) {
            return RunPresenter::NOTHING;
        }
        $seconds = (int) $now->diffInSeconds($at, true);

        return $seconds < 60 ? 'in < 1m' : 'in ' . self::duration($seconds - $seconds % 60);
    }

    /**
     * @return array{when: string, at: string, date: string}
     */
    public static function firing(Carbon $at, Carbon $now): array
    {
        $local = $at->copy()->setTimezone(self::DISPLAY_TIMEZONE);
        $today = $now->copy()->setTimezone(self::DISPLAY_TIMEZONE);

        return [
            'when' => self::countdown($at, $now),
            'at' => $local->format('H:i'),
            'date' => match (true) {
                $local->isSameDay($today) => 'today',
                $local->isSameDay($today->copy()->addDay()) => 'tomorrow',
                default => $local->format('j M'),
            },
        ];
    }
}
