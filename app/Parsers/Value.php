<?php

declare(strict_types=1);

namespace App\Parsers;

/**
 * Reads one value of a shop's decoded JSON, whose type is never guaranteed.
 */
final class Value
{
    /**
     * @return array<string, mixed>
     */
    public static function map(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $map = [];
        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $map[$key] = $item;
            }
        }

        return $map;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function listOfMaps(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $maps = [];
        foreach ($value as $item) {
            if (is_array($item)) {
                $maps[] = self::map($item);
            }
        }

        return $maps;
    }

    /**
     * @return array<mixed>
     */
    public static function items(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /**
     * @return list<string>
     */
    public static function stringList(mixed $value): array
    {
        if (is_string($value)) {
            return [$value];
        }

        return array_values(array_filter(self::items($value), is_string(...)));
    }

    public static function scalarString(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }

        return is_int($value) || is_float($value) ? (string) $value : null;
    }

    public static function nonEmptyString(mixed $value): ?string
    {
        $string = self::scalarString($value);

        return $string === '' ? null : $string;
    }

    public static function trimmedString(mixed $value): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
    }

    public static function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : null;
    }

    public static function float(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    public static function numericString(mixed $value): ?string
    {
        return is_numeric($value) ? (string) $value : null;
    }
}
