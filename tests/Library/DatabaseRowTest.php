<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Repositories\DatabaseRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class DatabaseRowTest extends TestCase
{
    public function testAMissingRowStaysNull(): void
    {
        self::assertNull(DatabaseRow::nullable(null));
        self::assertSame(7, DatabaseRow::nullable((object) [
            'id' => 7,
        ])?->int('id'));
    }

    #[DataProvider('textValues')]
    public function testNullableStringReadsScalars(mixed $value, ?string $expected): void
    {
        self::assertSame($expected, $this->row($value)->nullableString('v'));
    }

    /**
     * @return iterable<string, array{mixed, string|null}>
     */
    public static function textValues(): iterable
    {
        yield 'null' => [null, null];
        yield 'text' => ['abc', 'abc'];
        yield 'integer' => [12, '12'];
        yield 'float' => [1.5, '1.5'];
    }

    public function testNullableStringRejectsABoolean(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains('Database column v must contain string or null.');

        $this->row(true)->nullableString('v');
    }

    #[DataProvider('numbers')]
    public function testNullableFloatReadsPostgresSpellings(mixed $value, ?float $expected): void
    {
        self::assertSame($expected, $this->row($value)->nullableFloat('v'));
    }

    /**
     * @return iterable<string, array{mixed, float|null}>
     */
    public static function numbers(): iterable
    {
        yield 'null' => [null, null];
        yield 'integer' => [12, 12.0];
        yield 'float' => [1.5, 1.5];
        yield 'numeric' => ['12.50', 12.5];
    }

    #[DataProvider('notNumbers')]
    public function testFloatNamesTheColumnWithoutANumber(mixed $value, string $message): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $this->row($value)->float('v');
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function notNumbers(): iterable
    {
        yield 'null' => [null, 'Database column v must contain number.'];
        yield 'text' => ['abc', 'Database column v must contain number or null.'];
    }

    #[DataProvider('booleans')]
    public function testNullableBoolReadsPostgresSpellings(mixed $value, ?bool $expected): void
    {
        self::assertSame($expected, $this->row($value)->nullableBool('v'));
    }

    /**
     * @return iterable<string, array{mixed, bool|null}>
     */
    public static function booleans(): iterable
    {
        yield 'null' => [null, null];
        yield 'native false' => [false, false];
        yield 'one' => [1, true];
        yield 'zero' => [0, false];
        yield 't' => ['t', true];
        yield 'f' => ['f', false];
    }

    private function row(mixed $value): DatabaseRow
    {
        return DatabaseRow::from([
            'v' => $value,
        ]);
    }
}
