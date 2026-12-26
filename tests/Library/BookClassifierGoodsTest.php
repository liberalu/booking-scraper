<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Support\BookClassifier;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BookClassifierGoodsTest extends TestCase
{
    /**
     * @param list<string> $categories
     */
    #[DataProvider('listings')]
    public function testTellsGoodsFromBooks(bool $expected, string $title, array $categories = [], ?string $isbn = null): void
    {
        $data = [
            'title' => $title,
            'categories' => $categories,
            'isbn' => $isbn,
            'author' => 'Vardenis',
            'format' => 'paperback',
        ];

        self::assertSame($expected, BookClassifier::isGoods($data));
        self::assertSame($expected, BookClassifier::rejectsListing($data));
        self::assertSame($expected ? 'non_book' : 'book', BookClassifier::inferType($data));
        self::assertSame(!$expected, BookClassifier::classify([
            ...$data,
            'categories' => [...$categories, 'Grožinė literatūra'],
        ])['is_book_product']);
    }

    public static function listings(): Iterator
    {
        $isbn = '9786090901595';
        $shelf = ['Grožinė literatūra', 'Lietuvių literatūra'];

        yield 'film' => [true, 'Broliai (DVD)', $shelf];
        yield 'film with an ISBN' => [true, 'Broliai (2 DVD)', $shelf, $isbn];
        yield 'book with a film' => [false, 'Neda (su DVD)', $shelf];
        yield 'music' => [true, 'Alaus Baro dainos (CD)', $shelf];
        yield 'book with a disc' => [false, 'Vakarų žemaičiai (su CD)', $shelf];
        yield 'textbook on a disc' => [false, 'Elektros įranga (CD)', $shelf, $isbn];
        yield 'audiobook on a disc' => [false, '33 sonetai (CD)', ['Audioknygos. CD ir DVD', 'Audioknygos']];
        yield 'business course on a disc' => [false, 'Atkaklumo galia pardavimuose (4 CD)', ['Dalykinė literatūra', 'Verslo, finansų knygos']];
        yield 'fairy tales on a disc' => [false, 'Kiškio pasakos (2 CD)', $shelf];
        yield 'music shelf' => [true, 'Gyvenimo pasakos (CD)', ['Audioknygos. CD ir DVD', 'Muzika', 'Folkloras CD']];
        yield 'music with an ISBN' => [true, 'Negirdėta Lietuva (CD)', ['Folkloras CD'], $isbn];
        yield 'calendar with an ISBN' => [true, 'Bitininko kalendorius 2023 m.', ['Sieniniai kalendoriai'], $isbn];
        yield 'calendar without an ISBN' => [true, 'Žiniuonis', ['Sieniniai kalendoriai']];
        yield 'game with an ISBN' => [true, 'Žaidimas „Tip Tap“', ['Stalo žaidimai'], $isbn];
        yield 'book on the shelf of games' => [false, 'Matematiniai žaidimai 1-4 klasei', ['Stalo žaidimai'], $isbn];
        yield 'book on the shelf of films' => [false, 'Babe - The Sheep-Pig', ['Filmai vaikams DVD'], $isbn];
        yield 'songbook with a disc' => [false, 'Lietuvių dainos Amerikoje (+CD)', ['Folkloras CD'], $isbn];
        yield 'exercise book' => [false, 'Chemija. Pratybų sąsiuvinis', ['Vadovėliai ir pratybos'], $isbn];
        yield 'novel about a game' => [false, 'Sostų žaidimas', $shelf];
    }

    public function testNothingWithoutATitleIsGoods(): void
    {
        self::assertFalse(BookClassifier::isGoods([
            'categories' => ['Stalo žaidimai'],
        ]));
    }
}
