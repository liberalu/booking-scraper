<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Obuolys\Parser;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ObuolysParserTest extends TestCase
{
    public function testReadsTheListing(): void
    {
        $listing = Parser::parseCategoryPage($this->fixture('products_page.json'))->toArray();

        self::assertNull($listing['total']);
        self::assertCount(4, $listing['products']);
        [$paper, $ebook, $audiobook, $cards] = $listing['products'];
        $this->assertFields([
            'url' => 'https://obuolys.lt/products/minties-milzinai-02-einstein',
            'title' => 'Pasaulis, kaip jį matau: apie gyvenimą, laisvę ir žmogų',
            'price' => '24.99',
            'price_original' => null,
            'in_stock' => true,
            'sku' => 'MM-2027-02',
            'publisher' => 'OBUOLYS',
            'image_url' => 'https://cdn.shopify.com/s/files/1/0774/4611/9754/files/mm-02.jpg?v=1795778207',
            'type' => 'book',
            'format' => 'hardcover',
            'categories' => [],
            'properties' => null,
        ], $paper);
        // A null here would erase the ISBN an earlier scan found.
        self::assertArrayNotHasKey('isbn', $paper);
        $this->assertFields([
            'isbn' => '9786095020192',
            'type' => 'ebook',
            'format' => 'ebook',
        ], $ebook);
        $this->assertFields([
            'isbn' => '9786094843518',
            'type' => 'audio',
            'format' => 'audiobook',
            'categories' => ['Psichologija', 'Sveikata'],
            'properties' => [
                'narrator' => 'Aldas Stulpinas',
            ],
        ], $audiobook);
        $this->assertFields([
            'type' => 'non_book',
            'format' => null,
        ], $cards);
    }

    #[DataProvider('unreadableListings')]
    public function testAnUnreadableListingIsEmpty(string $body): void
    {
        self::assertSame([], Parser::parseCategoryPage($body)->toArray()['products']);
    }

    public static function unreadableListings(): Iterator
    {
        yield 'rate limit message' => ['local_rate_limited'];
        yield 'products without a handle' => ['{"products":["junk",{"title":"Knyga"}]}'];
    }

    public function testAProductWithoutAHandleDoesNotEndTheListing(): void
    {
        $products = Parser::parseCategoryPage('{"products":[{"title":"Knyga"},{"handle":"kita"}]}')->toArray()['products'];

        self::assertSame(['https://obuolys.lt/products/kita'], array_column($products, 'url'));
    }

    public function testTheIsbnMayBeTheSkuNextToAnotherBarcode(): void
    {
        $parsed = Parser::parseProductPage((string) json_encode([
            'handle' => 'knyga',
            'type' => 'Books',
            'tags' => [7, 'zanras: Psichologija '],
            'variants' => [[
                'barcode' => '4771234567898',
                'sku' => '9786095020192',
            ], 'junk'],
        ]))->fields;

        $this->assertFields([
            'isbn' => '9786095020192',
            'categories' => ['Psichologija'],
            'in_stock' => false,
        ], $parsed);
    }

    public function testScansTheAjaxProduct(): void
    {
        $url = 'https://obuolys.lt/products/knyga';

        self::assertSame([
            'url' => 'https://obuolys.lt/products/knyga.js',
            'headers' => [
                'Accept' => 'application/json',
            ],
        ], Parser::rewriteScanUrl($url));

        $parsed = Parser::parseProductPage((string) json_encode([
            'handle' => 'knyga',
            'title' => 'Knyga',
            'description' => '<p>Apie</p>',
            'vendor' => 'OBUOLYS',
            'type' => 'Books',
            'tags' => ['minksti_virseliai'],
            'featured_image' => '//obuolys.lt/cdn/a.jpg',
            'variants' => [[
                'sku' => 'KN-1',
                'barcode' => '9786095020192',
                'price' => 1198,
                'compare_at_price' => 1500,
                'available' => false,
            ], [
                'available' => true,
            ]],
        ]))->fields;

        $this->assertFields([
            'title' => 'Knyga',
            'description' => '<p>Apie</p>',
            'price' => '11.98',
            'price_original' => '15.00',
            'in_stock' => true,
            'isbn' => '9786095020192',
            'sku' => 'KN-1',
            'image_url' => 'https://obuolys.lt/cdn/a.jpg',
            'format' => 'paperback',
            'type' => 'book',
            'is_book_product' => true,
        ], $parsed);
    }

    public function testCardsAreNotABook(): void
    {
        $parsed = Parser::parseProductPage('{"handle":"kortos","title":"Kortos","type":"Kortos","variants":[]}')->fields;

        self::assertFalse($parsed['is_book_product']);
        self::assertFalse($parsed['in_stock']);
        self::assertNull($parsed['price']);
    }

    public function testAnUnreadableProductCountsAsAFailureNotAsANonBook(): void
    {
        self::assertSame([
            'title' => null,
            'is_book_product' => false,
            'book_score' => 0,
            'book_score_reasons' => [[
                'key' => Parser::REASON_API_ERROR,
                'points' => 0,
            ]],
        ], Parser::parseProductPage('local_rate_limited')->fields);
    }

    public function testThereIsNoSitemapDiscovery(): void
    {
        self::assertSame([], Parser::parseSitemapUrls('<urlset></urlset>'));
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

    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . '/../fixtures/obuolys/' . $name);
    }
}
