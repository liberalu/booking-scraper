<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Casts\PostgresTextArray;
use App\Models\ShopBook;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PostgresTextArrayLiteralTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[DataProvider('literals')]
    public function testParsesArrayLiterals(string $literal, array $expected): void
    {
        self::assertSame($expected, PostgresTextArray::parse($literal));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function literals(): iterable
    {
        yield 'nothing' => ['', []];
        yield 'empty array' => ['{}', []];
        yield 'space around the literal' => [' {Romanai,Poezija} ', ['Romanai', 'Poezija']];
        yield 'space around unquoted items' => ['{ Romanai , Poezija }', ['Romanai', 'Poezija']];
        yield 'space inside quotes is kept' => ['{" Romanai "}', [' Romanai ']];
        yield 'unquoted NULL first' => ['{NULL,Romanai}', ['Romanai']];
        yield 'unquoted NULL last' => ['{"Romanai",NULL}', ['Romanai']];
        yield 'quoted NULL is text' => ['{"NULL"}', ['NULL']];
        yield 'text that only ends with a brace' => ['Romanas {II}', ['Romanas {II}']];
    }

    public function testOnlyANullableColumnStaysNull(): void
    {
        $book = new ShopBook();
        $nullable = new PostgresTextArray('nullable');

        self::assertSame([], new PostgresTextArray()->get($book, 'categories', null, []));
        self::assertNull($nullable->get($book, 'categories', null, []));
        self::assertSame(['Romanai'], $nullable->get($book, 'categories', '{Romanai}', []));
    }

    /**
     * @param list<string>|string|null $value
     */
    #[DataProvider('storedValues')]
    public function testSetEncodesForPostgres(array|string|null $value, ?string $expected): void
    {
        self::assertSame($expected, new PostgresTextArray()->set(new ShopBook(), 'categories', $value, []));
    }

    /**
     * @return iterable<string, array{list<string>|string|null, string|null}>
     */
    public static function storedValues(): iterable
    {
        yield 'null' => [null, null];
        yield 'no items' => [[], '{}'];
        yield 'several items' => [['Romanai', 'Poezija'], '{"Romanai","Poezija"}'];
        yield 'one bare string' => ['Romanai', '{"Romanai"}'];
    }
}
