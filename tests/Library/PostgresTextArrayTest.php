<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Casts\PostgresTextArray;
use App\Support\Database;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;
use Tests\Support\Typed;

final class PostgresTextArrayTest extends TestCase
{
    public static function arrays(): Iterator
    {
        yield 'empty' => [[]];
        yield 'plain' => [['Romanai']];
        yield 'diacritics' => [['Grožinė literatūra', 'Romanai']];
        yield 'embedded comma' => [['Knygos, žurnalai', 'Kita']];
        yield 'embedded quotes' => [['say "hi"']];
        yield 'backslash' => [['a\\b']];
        yield 'braces' => [['{not an array}']];
        yield 'lookalike null' => [['NULL']];
        yield 'breadcrumb' => [['Pradžia', 'Knygos', 'Grožinė literatūra', 'Romanai']];
    }

    /**
     * @param list<string> $items
     */
    #[DataProvider('arrays')]
    public function testRoundTripsThroughPostgres(array $items): void
    {
        $connection = Database::boot($this->dsn())->getConnection();

        $literal = Typed::string($connection->scalar(
            'select (?::text[])::text as arr',
            [PostgresTextArray::encode($items)],
        ));

        self::assertSame($items, PostgresTextArray::parse($literal));
    }

    public function testServerEmittedLiteralParses(): void
    {
        $connection = Database::boot($this->dsn())->getConnection();
        $literal = Typed::string($connection->scalar(
            "select array['Grožinė literatūra','Knygos, žurnalai','say \"hi\"']::text as arr",
        ));

        self::assertSame(
            ['Grožinė literatūra', 'Knygos, žurnalai', 'say "hi"'],
            PostgresTextArray::parse($literal),
        );
    }

    private function dsn(): string
    {
        return TestDatabase::dsn();
    }
}
