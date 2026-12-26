<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Parsers\Value;
use PHPUnit\Framework\TestCase;

final class ParserValueTest extends TestCase
{
    public function testMapKeepsOnlyNamedKeys(): void
    {
        self::assertSame([
            'a' => 1,
            'b' => null,
        ], Value::map([
            'a' => 1,
            5 => 'x',
            'b' => null,
        ]));
        self::assertSame([], Value::map('a'));
    }

    public function testListOfMapsSkipsWhatIsNotAMap(): void
    {
        self::assertSame([[
            'a' => 1,
        ], []], Value::listOfMaps(['x', [
            'a' => 1,
            0 => 2,
        ], null, []]));
        self::assertSame([], Value::listOfMaps(null));
    }

    public function testItemsKeepsEveryKey(): void
    {
        self::assertSame([
            'a' => 1,
            5 => 'x',
        ], Value::items([
            'a' => 1,
            5 => 'x',
        ]));
        self::assertSame([], Value::items('x'));
    }

    public function testStringListAcceptsOneStringOrMany(): void
    {
        self::assertSame(['a'], Value::stringList('a'));
        self::assertSame(['a', 'b'], Value::stringList(['a', 1, 'b', null]));
        self::assertSame([], Value::stringList(3));
    }

    public function testScalarStringLeavesOutBooleans(): void
    {
        self::assertSame(['', '5', '1.5', null, null], array_map(Value::scalarString(...), ['', 5, 1.5, true, []]));
    }

    public function testNonEmptyStringKeepsWhitespace(): void
    {
        self::assertSame([null, ' ', '0', null], array_map(Value::nonEmptyString(...), ['', ' ', 0, null]));
    }

    public function testTrimmedString(): void
    {
        self::assertSame(['a', '7', null, null, null], array_map(Value::trimmedString(...), [' a ', 7, '  ', null, ['a']]));
    }

    public function testIntegerTakesWholeNumbersOnly(): void
    {
        self::assertSame(
            [12, 12, -3, null, null, null, null, null],
            array_map(Value::integer(...), [12, '12', '-3', '12a', 'a12', '1.5', 1.5, null]),
        );
    }

    public function testNumbers(): void
    {
        self::assertSame([9.0, 9.5, null], array_map(Value::float(...), [9, '9.5', 'x']));
        self::assertSame(['9', '9.50', null], array_map(Value::numericString(...), [9, '9.50', 'x']));
    }
}
