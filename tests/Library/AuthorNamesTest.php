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

    /**
     * @param list<string> $expected
     */
    #[DataProvider('peopleFields')]
    public function testReadsThePeopleOutOfAnAuthorField(string $raw, array $expected): void
    {
        self::assertSame($expected, AuthorNames::people($raw));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function peopleFields(): iterable
    {
        yield 'one person' => [' Ona  Lukauskaitė-Poškienė ', ['Ona Lukauskaitė-Poškienė']];
        yield 'apostrophe' => ["William S. O'Keefe", ["William S. O'Keefe"]];
        yield 'list without spaces' => ['Friederike Jin,Lutz Rohrmann', ['Friederike Jin', 'Lutz Rohrmann']];
        yield 'semicolons' => ['Friederike Jin;Lutz Rohrmann', ['Friederike Jin', 'Lutz Rohrmann']];
        yield 'one per line' => ["Tadas Vidmantas\r\nDmitrijus Babičius", ['Tadas Vidmantas', 'Dmitrijus Babičius']];
        yield 'surname first' => ['Eco,Umberto', ['Eco Umberto']];
        yield 'surname first with a space' => ['Eco , Umberto', ['Eco Umberto']];
        yield 'initial without a space' => ['C.S.Lewis', ['C. S. Lewis']];
        yield 'original spelling' => ['Levas Tolstojus (Lev Tolstoj)', ['Levas Tolstojus']];
        yield 'role in brackets' => ['Vida Girininkienė (vyr. red.)', []];
        yield 'role in front' => ['Sud. Lina Beatričė Žukauskienė', []];
        yield 'role with a colon' => ['Sudarė: Birutė Vyšniauskaitė', []];
        yield 'compiler' => ['Sudarytoja Oksana Vasiliauskienė', []];
        yield 'publisher' => ['S.Jokužio leidykla-spaustuvė', []];
        yield 'format' => ['Elektroninė knyga', []];
        yield 'one word' => ['Paperblanks', []];
        yield 'digits' => ['B2 - C1 Levels', []];
        yield 'lost letter' => ['Anne-Fran?oise Ducrot', []];
        yield 'nothing' => ['', []];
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
