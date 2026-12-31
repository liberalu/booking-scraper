<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Support\BookIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pairs the library's catalogue really lists under one ISBN.
 */
final class BookIdentityTest extends TestCase
{
    /**
     * @param list<string> $people
     * @param list<string> $otherPeople
     */
    #[DataProvider('differentBooks')]
    #[DataProvider('sameBook')]
    public function testAreDifferentBooks(
        string $title,
        array $people,
        string $otherTitle,
        array $otherPeople,
        bool $expected,
    ): void {
        self::assertSame($expected, BookIdentity::areDifferentBooks($title, $people, $otherTitle, $otherPeople));
        self::assertSame($expected, BookIdentity::areDifferentBooks($otherTitle, $otherPeople, $title, $people));
    }

    /**
     * @return iterable<string, array{string, list<string>, string, list<string>, bool}>
     */
    public static function differentBooks(): iterable
    {
        yield 'nothing in common' => ['Miško entomologija', ['Žiogas, Algimantas'], 'Miško ūkio reformos žingsniai 1998-aisiais', ['Tebėra, Albinas'], true];
        yield 'Cyrillic, whose letters share bytes' => ['Брида', ['Coelho, Paulo'], 'Комната с видом на огни', ['Андреева, Наталья'], true];
        yield 'surnames alike only in the ending' => ['Laimingos dienos', ['Dailidienė, Joana'], 'Virpesių mechanika', ['Bubulienė, Ona'], true];
        yield 'a title in capitals' => ['LAIMINGOS DIENOS', ['Kmitienė, Liudmila'], 'Virpesių mechanika', ['Bubulis, Ona'], true];
        yield 'an author in Hebrew' => ['Grožis lyg žaizda', ['Kurniawan, Eka'], 'Užeina kartą arklys į barą', ['גרוסמן, דויד'], true];
    }

    /**
     * @return iterable<string, array{string, list<string>, string, list<string>, bool}>
     */
    public static function sameBook(): iterable
    {
        yield 'a misprint in the title' => ['Записки фоторепортера', ['Пешков, Владимир'], 'Записки фотарепортера', ['Песков, Василий'], false];
        yield 'a longer title' => ['Makroekonomika', ['Čiburienė, Jadvyga'], 'Makroekonomika ir jos politikos pagrindai Lietuvoje', ['Navickas, Valentinas'], false];
        yield 'one person of several' => ['Lehrbuch', ['Butler, Ellen', 'Daniels, Albert (1950–)'], 'Mittelpunkt B2', ['Estermann, Christian', 'Daniels, A.'], false];
        yield 'an author transliterated' => ['Строительство тела', ['Weider, Joe (1919-2013)'], 'Как накачать мышцы', ['Вейдер, Джо'], false];
        yield 'a title in another script' => ['Bible basics', ['Heaster, Duncan'], 'Основы Библии', ['Петров, Иван'], false];
        yield 'half the letters of the title' => ['Lapė', ['Kmitienė, Liudmila'], 'Lama', ['Bubulis, Ona'], false];
        yield 'just enough of a transliterated surname' => ['Agurkai', ['Miler, Jan'], 'Žydinčios vyšnios šakelė', ['Милан, Ян'], false];
        yield 'nobody named' => ['Agurkai', ['Kmitienė, Liudmila'], 'Žydinčios vyšnios šakelė', [], false];
        yield 'a name of no letters' => ['Agurkai', ['Kmitienė, Liudmila'], 'Žydinčios vyšnios šakelė', ['***'], false];
        yield 'a title of no letters' => ['...', ['Kmitienė, Liudmila'], '***', ['Kurniawan, Eka'], false];
    }
}
