<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Support\AuthorNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AuthorNamesTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[DataProvider('authorStrings')]
    public function testSplitsAnAuthorString(?string $raw, array $expected): void
    {
        self::assertSame($expected, AuthorNames::split($raw));
    }

    /**
     * @return iterable<string, array{string|null, list<string>}>
     */
    public static function authorStrings(): iterable
    {
        yield 'null' => [null, []];
        yield 'blank' => ['   ', []];
        yield 'leading separator' => ['; Jonas Biliūnas; Žemaitė', ['Jonas Biliūnas', 'Žemaitė']];
        yield 'empty part between' => ['Jonas Biliūnas;; Žemaitė', ['Jonas Biliūnas', 'Žemaitė']];
        yield 'only a separator' => [' ; ', [';']];
        yield 'one author' => ['Solo Author', ['Solo Author']];
        yield 'comma' => ['A, B', ['A', 'B']];
        yield 'semicolon' => ['A; B', ['A', 'B']];
        yield 'ampersand' => ['A & B', ['A', 'B']];
        yield 'slash' => ['A / B', ['A', 'B']];
        yield 'and' => ['A and B', ['A', 'B']];
        yield 'ir' => ['A ir B', ['A', 'B']];
        yield 'comma without a space' => ['Tolkien,J.R.R.', ['Tolkien,J.R.R.']];
    }

    #[DataProvider('authorNames')]
    public function testNormalisesAnAuthorName(string $name, string $expected): void
    {
        self::assertSame($expected, AuthorNames::normalize($name));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function authorNames(): iterable
    {
        yield 'lithuanian capitals' => ['ŽEMAITĖ', 'žemaitė'];
        yield 'outer and inner spaces' => ["  Jonas \t Biliūnas ", 'jonas biliūnas'];
        yield 'outer no-break spaces' => ["\u{A0}Jonas\u{A0}Biliūnas\u{A0}", 'jonas biliūnas'];
    }
}
