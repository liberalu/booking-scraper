<?php

declare(strict_types=1);

namespace App\Crawler;

/**
 * A value as a shop gave it, turned into text for checks and issue reports.
 */
final class RawValue
{
    public static function scalar(mixed $value): ?string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : null;
    }

    public static function display(mixed $value): string
    {
        $encoded = self::scalar($value) ?? json_encode($value);

        return is_string($encoded) ? $encoded : get_debug_type($value);
    }
}
