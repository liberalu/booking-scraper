<?php

declare(strict_types=1);

namespace App\Support;

use Cron\CronExpression;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Throwable;

/**
 * When a cron expression fires next. Expressions are UTC, as in CronSchedule.
 */
final class CronTimetable
{
    /**
     * Null when the expression is invalid or never fires.
     */
    public static function next(string $expression, Carbon $after): ?Carbon
    {
        try {
            return Date::instance((new CronExpression($expression))->getNextRunDate($after))->utc();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<Carbon>
     */
    public static function upcoming(string $expression, Carbon $after, int $count): array
    {
        $upcoming = [];
        $cursor = $after;
        while (count($upcoming) < $count) {
            $next = self::next($expression, $cursor);
            if (!$next instanceof Carbon) {
                break;
            }
            $upcoming[] = $next;
            $cursor = $next->copy()->addSecond();
        }

        return $upcoming;
    }
}
