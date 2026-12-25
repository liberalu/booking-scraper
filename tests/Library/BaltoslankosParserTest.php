<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Baltoslankos\Parser;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BaltoslankosParserTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/baltoslankos/';

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('listingProducts')]
    public function testReadsAListingProduct(int $index, array $expected): void
    {
        $products = Parser::parseCategoryPage($this->fixture('products_page.json'))->toArray()['products'];

        $this->assertFields($expected, $products[$index]);
    }

    public static function listingProducts(): Iterator
    {
        yield 'discounted paper book' => [0, [
            'url' => 'https://baltoslankos.lt/p/apie-moteris-ir-druska-3371',
            'title' => 'Apie moteris ir druską',
            'author' => 'Gabriela Garcia',
            'publisher' => 'Baltos lankos',
            'price' => '3.00',
            'price_original' => '10.02',
            'in_stock' => true,
            'sku' => '978609479465',
            'type' => 'book',
            'format' => null,
            'properties' => null,
        ]];
        yield 'audiobook by two authors' => [1, [
            'author' => 'Fumitake Koga, Ichiro Kishimi',
            'price' => '17.33',
            'price_original' => null,
            'type' => 'audio',
            'format' => 'audiobook',
            'properties' => [
                'narrator' => 'Audrius Čaikauskas',
            ],
        ]];
        yield 'e-book' => [2, [
            'price' => '18.07',
            'type' => 'ebook',
            'format' => 'ebook',
        ]];
        yield 'gift card' => [3, [
            'type' => 'non_book',
            'format' => null,
        ]];
        yield 'free audiobook' => [4, [
            'price' => '0.00',
            'type' => 'audio',
        ]];
    }

    public function testReadsTheListingTotal(): void
    {
        self::assertSame(2645, Parser::parseCategoryPage($this->fixture('products_page.json'))->toArray()['total']);
    }

    public function testListingImagesAreAbsolute(): void
    {
        $image = Parser::parseCategoryPage($this->fixture('products_page.json'))->toArray()['products'][0]['image_url'] ?? null;

        self::assertIsString($image);
        self::assertStringStartsWith('https://img.baltoslankos.lt/unsafe/', $image);
    }

    #[DataProvider('unreadableListings')]
    public function testAnUnreadableListingIsEmpty(string $body): void
    {
        self::assertSame([
            'products' => [],
            'total' => null,
        ], Parser::parseCategoryPage($body)->toArray());
    }

    public static function unreadableListings(): Iterator
    {
        yield 'html' => ['<html></html>'];
        yield 'products without an address' => ['{"hydra:member":["junk",{"id":1},{"slug":"knyga"}]}'];
    }

    public function testAnUnreadableEntryDoesNotHideTheOnesAfterIt(): void
    {
        $products = Parser::parseCategoryPage((string) json_encode([
            'hydra:member' => ['junk', [
                'id' => 1,
            ], [
                'id' => 7,
                'slug' => 'knyga',
                'defaultVariant' => [
                    'prices' => [
                        'price' => 10597,
                    ],
                ],
                'images' => ['junk', [
                    'path' => '/a.webp',
                ]],
                'productTaxons' => ['junk', [
                    'name' => 'Romanai',
                ], [
                    'name' => null,
                ], [
                    'name' => 'Drama',
                ]],
                'attributeValues' => [[
                    'attributeCode' => 'author',
                    'value' => 'Vardenis',
                ], [
                    'attributeCode' => 'author',
                    'value' => null,
                ]],
            ]],
        ]))->toArray()['products'];

        self::assertCount(1, $products);
        $this->assertFields([
            'url' => 'https://baltoslankos.lt/p/knyga-7',
            'price' => '105.97',
            'image_url' => 'https://img.baltoslankos.lt/unsafe/a.webp',
            'categories' => ['Romanai', 'Drama'],
            'author' => 'Vardenis',
        ], $products[0]);
    }

    public function testNamesAreUnescaped(): void
    {
        $data = Parser::parseProductPage(
            '<a href="/a/autorius/maggie-o-farrell" class="product-author">Maggie O&#39;Farrell</a>',
        )->fields;

        self::assertSame("Maggie O'Farrell", $data['author']);
    }

    public function testAnUnavailableListingProductIsOutOfStock(): void
    {
        $products = Parser::parseCategoryPage(
            '{"hydra:member":[{"id":7,"slug":"knyga","author":"Vardenis","defaultVariant":{"inStock":false}}]}',
        )->toArray()['products'];

        $this->assertFields([
            'in_stock' => false,
            'author' => 'Vardenis',
            'price' => null,
        ], $products[0]);
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('productPages')]
    public function testReadsAProductPage(string $fixture, array $expected): void
    {
        $this->assertFields($expected, Parser::parseProductPage($this->fixture($fixture))->fields);
    }

    public static function productPages(): Iterator
    {
        yield 'discounted paper book' => ['product_page.html', [
            'title' => 'Apie moteris ir druską',
            'author' => 'Gabriela Garcia',
            'isbn' => '9786094794650',
            'sku' => '978609479465',
            'publisher' => 'Baltos lankos',
            'year' => 2021,
            'pages' => 240,
            'price' => '3',
            'price_original' => '10.02',
            'in_stock' => true,
            'cover_type' => 'Kietas',
            'format' => 'hardcover',
            'translator' => 'Jovita Groblytė-Hazarika',
            'categories' => ['Grožinė literatūra', 'Šeimos istorijos, sagos'],
            'properties' => [
                'language' => 'Lietuvių',
            ],
            'is_book_product' => true,
            'type' => 'book',
        ]];
        yield 'audiobook listing the binding of its paper edition' => ['audiobook_page.html', [
            'author' => 'Fumitake Koga, Ichiro Kishimi',
            'isbn' => '9786090901588',
            'price' => '17.33',
            'price_original' => null,
            'cover_type' => null,
            'format' => 'audiobook',
            'duration' => '7 val. 18 min.',
            'narrator' => 'Audrius Čaikauskas',
            'categories' => ['Negrožinė literatūra'],
            'type' => 'audio',
        ]];
        yield 'e-book' => ['ebook_page.html', [
            'isbn' => '9786090157749',
            'year' => 2023,
            'format' => 'ebook',
            'type' => 'ebook',
        ]];
        yield 'bundle without ISBN or author' => ['bundle_page.html', [
            'author' => null,
            'isbn' => null,
            'sku' => 'LEGACY-3006',
            'price' => '10.7',
            'price_original' => '19.57',
            'format' => 'book',
            'is_book_product' => true,
            'type' => 'book',
        ]];
        yield 'merchandise with an internal code for an ISBN' => ['badge_page.html', [
            'isbn' => null,
            'is_book_product' => false,
            'type' => 'non_book',
        ]];
        yield 'book withdrawn from sale' => ['withdrawn_page.html', [
            'title' => 'Gomora',
            'isbn' => '9789955231424',
            'sku' => '978995523142',
            'publisher' => 'Baltos lankos',
            'price' => null,
            'in_stock' => false,
            'format' => 'paperback',
            'is_book_product' => true,
        ]];
    }

    public function testReadsTheRating(): void
    {
        $data = Parser::parseProductPage($this->fixture('audiobook_page.html'))->fields;

        self::assertIsString($data['rating']);
        self::assertIsNumeric($data['rating']);
        self::assertIsInt($data['review_count']);
        self::assertGreaterThan(0, $data['review_count']);
    }

    public function testAThousandsPriceKeepsItsDigits(): void
    {
        $data = Parser::parseProductPage(
            "<li data-test=\"product-price-original-item-0\"><span>Originali kaina: </span> 1\u{a0}234,50 €</li>",
        )->fields;

        self::assertSame('1234.50', $data['price_original']);
    }

    public function testAPageWithoutAProductIsNotABook(): void
    {
        $this->assertFields([
            'title' => null,
            'is_book_product' => false,
            'type' => 'non_book',
        ], Parser::parseProductPage('<html></html>')->fields);
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(self::FIXTURES . $name);
    }

    /**
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $actual
     */
    private function assertFields(array $expected, array $actual): void
    {
        foreach ($expected as $field => $value) {
            self::assertArrayHasKey($field, $actual);
            self::assertSame($value, $actual[$field], $field);
        }
    }
}
