<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Jotema\Parser;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JotemaParserTest extends TestCase
{
    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('productPages')]
    public function testReadsAProductPage(string $page, array $expected): void
    {
        $this->assertFields($expected, Parser::parseProductPage($this->fixture($page))->fields);
    }

    public static function productPages(): Iterator
    {
        yield 'discounted' => ['discounted_page.html', [
            'title' => 'Čia, Avalone',
            'author' => 'Tara Isabella Burton',
            'price' => '4.00',
            'price_original' => '12.00',
            'in_stock' => true,
            'isbn' => '9786094903489',
            'publisher' => 'Jotema',
            'image_url' => 'https://www.jotema.lt/uploads/Products/product_1103/cia-avalone_1725278538.jpg',
            'categories' => ['Grožinė literatūra'],
            'year' => 2024,
            'pages' => 320,
            'cover_type' => 'kietas',
            'format' => 'hardcover',
            'translator' => 'Gabrielė Gailiūtė-Bernotienė',
            'type' => 'book',
            'is_book_product' => true,
            'book_score' => 10,
        ]];
        yield 'no longer sold, with a mistyped ISBN-10 label' => ['withdrawn_page.html', [
            'title' => 'Midlseksas',
            'price' => null,
            'price_original' => null,
            'in_stock' => false,
            'isbn' => '9789955130581',
            'year' => 2006,
            'pages' => 476,
            'is_book_product' => true,
        ]];
    }

    public function testRepairsAMisprintedIsbnPrefix(): void
    {
        $parsed = Parser::parseProductPage(
            '<div class="book_data"><h1>Santuoka</h1><div class="desc">Jotema, 2026 m.<div>ISBN 987-609-490-515-5</div></div></div>',
        )->fields;

        self::assertSame('9786094905155', $parsed['isbn']);
    }

    public function testReadsTheListing(): void
    {
        $listing = Parser::parseCategoryPage($this->fixture('category_page.html'))->toArray();

        self::assertCount(3, $listing['products']);
        self::assertSame(84 * 12, $listing['total']);
        [$discounted, $plain, $withdrawn] = $listing['products'];
        $this->assertFields([
            'url' => 'https://www.jotema.lt/Produktas/cia-Avalone/',
            'title' => 'Čia, Avalone',
            'author' => 'Tara Isabella Burton',
            'price' => '4.00',
            'price_original' => '12.00',
            'in_stock' => true,
            'publisher' => 'Jotema',
            'type' => 'book',
        ], $discounted);
        $this->assertFields([
            'price' => '10.00',
            'price_original' => null,
        ], $plain);
        $this->assertFields([
            'url' => 'https://www.jotema.lt/Produktas/Tukstantis-sauliu-skaisciu/',
            'price' => null,
            'in_stock' => false,
        ], $withdrawn);
    }

    #[DataProvider('emptyListings')]
    public function testAPageWithoutBooksIsEmpty(string $html): void
    {
        self::assertSame([
            'products' => [],
            'total' => null,
        ], Parser::parseCategoryPage($html)->toArray());
    }

    public static function emptyListings(): Iterator
    {
        yield 'past the last page' => ['<html></html>'];
        yield 'card without a link' => ['<div class="block-books"><div class="item">x</div></div>'];
        yield 'card with an empty link' => ['<div class="block-books"><div class="item"><a class="book-title">x</a></div></div>'];
    }

    public function testASingleLinkToTheNextPageGivesTheTotal(): void
    {
        self::assertSame(24, Parser::parseCategoryPage('<a href="/a?cntnt01page=2">2</a>')->toArray()['total']);
    }

    public function testACardWithoutALinkIsLeftOut(): void
    {
        $products = Parser::parseCategoryPage(
            '<div class="block-books"><div class="item">x</div><div class="item"><a class="book-title" href="/a?p=2">A</a></div></div>',
        )->toArray()['products'];

        self::assertSame([0], array_keys($products));
        self::assertSame('/a', $products[0]['url']);
    }

    public function testTheDescriptionHasNoSpaceAroundIt(): void
    {
        $parsed = Parser::parseProductPage(
            '<div class="book_data"><div class="block-tabs"><div class="collapsable"> <p>Apie</p> </div></div></div>',
        )->fields;

        self::assertSame('<p>Apie</p>', $parsed['description']);
    }

    public function testAPageWithoutABookIsNotABook(): void
    {
        $parsed = Parser::parseProductPage('<html><body>404</body></html>')->fields;

        self::assertNull($parsed['title']);
        self::assertNull($parsed['description']);
        self::assertNull($parsed['image_url']);
        self::assertFalse($parsed['is_book_product']);
        self::assertSame('non_book', $parsed['type']);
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
        return (string) file_get_contents(__DIR__ . '/../fixtures/jotema/' . $name);
    }
}
