<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Tytoalba\Parser;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TytoalbaParserTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/tytoalba/';

    public function testReadsTheProductSitemap(): void
    {
        self::assertSame([
            'https://www.tytoalba.lt/irasyta-kauluose',
            'https://www.tytoalba.lt/kalifo-rumai',
            'https://www.tytoalba.lt/ida-is-seseliu-sodo',
        ], Parser::parseSitemapUrls($this->fixture('products.xml')));
    }

    public function testDecodesSitemapEntities(): void
    {
        self::assertSame(
            ["https://www.tytoalba.lt/x?a=1&b='2'"],
            Parser::parseSitemapUrls('<url><loc> https://www.tytoalba.lt/x?a=1&amp;b=&apos;2&apos; </loc></url>'),
        );
    }

    public function testAnEmptySitemapHasNoUrls(): void
    {
        self::assertSame([], Parser::parseSitemapUrls(''));
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('productPages')]
    public function testReadsAProductPage(string $fixture, array $expected): void
    {
        $data = Parser::parseProductPage($this->fixture($fixture))->fields;

        foreach ($expected as $field => $value) {
            self::assertSame($value, $data[$field] ?? null, $field);
        }
    }

    public static function productPages(): Iterator
    {
        yield 'discounted translation' => ['discounted_page.html', [
            'title' => 'Kudos',
            'author' => 'Rachel Cusk',
            'translator' => 'Viktorija Uzėlaitė',
            'publisher' => 'Tyto alba',
            'price' => '6.5',
            'price_original' => '12.5',
            'in_stock' => true,
            'isbn' => '9786094667671',
            'sku' => '7794',
            'year' => 2023,
            'pages' => 200,
            'cover_type' => 'kietas',
            'format' => 'hardcover',
            'categories' => ['Knygos'],
            'image_url' => 'https://www.tytoalba.lt/images/uploader/ku/kudos-1.png',
            'type' => 'book',
        ]];
        yield 'mistyped ISBN attribute falls back to the SKU' => ['product_page.html', [
            'title' => 'Laiškai prie kavos',
            'price' => '8',
            'price_original' => null,
            'isbn' => '9786094668562',
            'categories' => ['Knygos', 'Negrožinė', 'Psichologija, gyvenimo būdas, medicina'],
        ]];
        yield 'damaged copy carries the ISBN of the book' => ['damaged_page.html', [
            'title' => 'Trys tiesos apie Elsę (KNYGA SU DEFEKTAIS)',
            'price' => '4',
            'isbn' => '9786094664076',
            'type' => 'book',
        ]];
        yield 'upcoming book without an offer' => ['upcoming_page.html', [
            'title' => 'Būti mirties dula',
            'author' => 'Alma Beniulė',
            'price' => null,
            'in_stock' => false,
            'isbn' => null,
            'format' => 'book',
            'type' => 'book',
        ]];
        yield 'set of books, its title whole' => ['set_page.html', [
            'title' => 'KNYGŲ KOMPLEKTAS. „Namas Trado gatvėje“ + „Mergina iš Legaro gatvės“ + „Nepažįstamieji Montagju gatvėje“ + „Sugrįžimas į Trado gatvę“ + „Dvasios iš gretimos gatvės“ + „Kalėdos Trado gatvėje“ + „Palėpė Karalienės gatvėje“',
            'author' => null,
            'price' => '40',
            'isbn' => null,
            'is_book_product' => true,
            'type' => 'book',
        ]];
    }

    public function testDescriptionIsTheDescriptionTab(): void
    {
        $description = Parser::parseProductPage($this->fixture('product_page.html'))->fields['description'];

        self::assertIsString($description);
        self::assertStringContainsString('<p>LINA VĖŽELIENĖ-DIRMOTĖ', $description);
    }

    public function testJoinsSeveralValuesOfAnAttribute(): void
    {
        $data = Parser::parseProductPage(
            '<h1>X</h1><div class="product-attributes"><div data-attribute-name="Autorius">'
            . '<div class="product-attribute-value"><span class="db">Jonas O\'Brien</span><span class="db"> </span><span class="db">Ona</span></div></div></div>',
        )->fields;

        self::assertSame("Jonas O'Brien, Ona", $data['author']);
    }

    public function testANamelessCrumbIsNoCategory(): void
    {
        $data = Parser::parseProductPage(
            '<h1>X</h1><script type="application/ld+json">{"@type":"BreadcrumbList","itemListElement":'
            . '[{"item":{"name":"Pradžia"}},{"item":{}},{"item":{"name":"Knygos"}},{"item":{"name":"X"}}]}</script>',
        )->fields;

        self::assertSame(['Knygos'], $data['categories']);
    }

    #[DataProvider('damagedCodes')]
    public function testADamagedCopysCodeHoldsTheIsbn(string $sku): void
    {
        $page = '<h1>X (KNYGA SU DEFEKTAIS)</h1><script type="application/ld+json">{"@type":"Product","sku":"%s"}</script>';

        self::assertSame('9786094667671', Parser::parseProductPage(sprintf($page, $sku))->fields['isbn']);
    }

    public static function damagedCodes(): Iterator
    {
        yield ['9786094667671-DF'];
        yield ['9786094667671df'];
    }

    public function testACopySharingTheShopsSkuIsItsOwnListing(): void
    {
        $page = '<h1>X</h1><script type="application/ld+json">{"@type":"Product","productID":"%s","sku":"9786094667671"}</script>';

        $regular = Parser::parseProductPage(sprintf($page, '1'))->fields;
        $signed = Parser::parseProductPage(sprintf($page, '2'))->fields;

        self::assertSame($regular['isbn'], $signed['isbn']);
        self::assertNotSame($regular['sku'], $signed['sku']);
    }

    public function testAPageWithoutAProductIsNotABook(): void
    {
        $data = Parser::parseProductPage('<html><body></body></html>')->fields;

        self::assertNull($data['title']);
        self::assertSame('non_book', $data['type']);
    }

    private function fixture(string $name): string
    {
        $contents = file_get_contents(self::FIXTURES . $name);
        self::assertIsString($contents);

        return $contents;
    }
}
