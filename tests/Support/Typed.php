<?php

declare(strict_types=1);

namespace Tests\Support;

use PDOStatement;
use RuntimeException;
use stdClass;
use UnexpectedValueException;

/**
 * Checked narrowing for values that reach the tests untyped: database rows, decoded JSON, glob().
 */
final class Typed
{
    public static function int(mixed $value): int
    {
        return is_int($value) || (is_string($value) && is_numeric($value))
            ? (int) $value
            : throw self::unexpected('an integer', $value);
    }

    public static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : throw self::unexpected('a scalar', $value);
    }

    /**
     * @return list<string>
     */
    public static function strings(mixed $value): array
    {
        return array_map(self::string(...), array_values(self::array($value)));
    }

    /**
     * @return array<mixed>
     */
    public static function array(mixed $value): array
    {
        return is_array($value) ? $value : throw self::unexpected('an array', $value);
    }

    /**
     * @return array<string, mixed>
     */
    public static function map(mixed $value): array
    {
        $map = [];
        foreach (self::array($value) as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    public static function json(string $json): array
    {
        return self::map(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
    }

    public static function row(mixed $value): stdClass
    {
        return $value instanceof stdClass ? $value : throw self::unexpected('a database row', $value);
    }

    /**
     * @param array<mixed> $rows
     * @return list<stdClass>
     */
    public static function rows(array $rows): array
    {
        return array_map(self::row(...), array_values($rows));
    }

    public static function statement(PDOStatement|false $statement): PDOStatement
    {
        return $statement !== false ? $statement : throw new RuntimeException('the query was not prepared');
    }

    public static function file(string $path): string
    {
        $contents = file_get_contents($path);

        return $contents !== false ? $contents : throw new RuntimeException("cannot read {$path}");
    }

    /**
     * @return list<string>
     */
    public static function glob(string $pattern): array
    {
        $paths = glob($pattern);

        return $paths !== false ? $paths : throw new RuntimeException("cannot list {$pattern}");
    }

    private static function unexpected(string $expected, mixed $value): UnexpectedValueException
    {
        return new UnexpectedValueException("expected {$expected}, got " . get_debug_type($value));
    }
}
