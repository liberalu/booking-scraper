<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Mintis\Parser;
use App\Support\Config;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MintisParserTest extends TestCase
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
        yield 'in stock' => ['product_page.html', [
            'title' => 'Svastikos šešėlyje',
            'author' => 'Petras Stankeras',
            'price' => '30',
            'price_original' => null,
            'in_stock' => true,
            'isbn' => '9785417011368',
            'sku' => '2355',
            'publisher' => 'Mintis',
            'image_url' => 'https://www.mintis.eu/3709-large_default/svastikos-seselyje.jpg',
            'categories' => ['Istorija'],
            'year' => 2026,
            'pages' => 498,
            'cover_type' => 'kietas',
            'format' => 'hardcover',
            'type' => 'book',
            'is_book_product' => true,
            'book_score' => 7,
        ]];
        yield 'sold out' => ['sold_out_page.html', [
            'title' => 'Panelės ir našlės. 1 dalis.',
            'price' => '9',
            'in_stock' => false,
            'isbn' => '9785417010248',
        ]];
        yield 'calendar' => ['calendar_page.html', [
            'title' => 'Kalendorius Mūro istorijos 2027',
            'isbn' => null,
            'format' => null,
            'type' => 'non_book',
            'is_book_product' => false,
        ]];
    }

    public function testReadsADiscountAndRepeatedFeatures(): void
    {
        $parsed = Parser::parseProductPage($this->page([
            'name' => 'Knyga',
            'description' => ' ',
            'description_short' => 'Trumpai',
            'price_amount' => 7.5,
            'price_without_reduction' => 10,
            'has_discount' => true,
            'features' => [
                'junk',
                [
                    'name' => 'Autorius',
                    'value' => 'Pirmas',
                ],
                [
                    'name' => 'Autorius',
                    'value' => 'Antras',
                ],
                [
                    'name' => 'Psl.',
                    'value' => '~140',
                ],
                [
                    'name' => 'ean13',
                    'value' => '9786099520612',
                ],
            ],
        ]))->fields;

        $this->assertFields([
            'author' => 'Pirmas, Antras',
            'description' => 'Trumpai',
            'price' => '7.5',
            'price_original' => '10',
            'in_stock' => false,
            'isbn' => '9786099520612',
            'publisher' => null,
            'pages' => 140,
            'year' => null,
            'categories' => [],
        ], $parsed);
    }

    public function testTheFullerFieldWinsAndABlankOneIsIgnored(): void
    {
        $parsed = Parser::parseProductPage($this->page([
            'name' => 'Knyga',
            'description' => 'Ilgai',
            'description_short' => 'Trumpai',
            'price_without_reduction' => 10,
            'features' => [
                [
                    'name' => 'Autorius',
                    'value' => 'Pirmas',
                ],
                [
                    'name' => 'Autorius',
                    'value' => ' ',
                ],
                [
                    'name' => 'ISBN / EAN',
                    'value' => '4777000008638',
                ],
                [
                    'name' => 'ean13',
                    'value' => '9786099520612',
                ],
            ],
        ]))->fields;

        $this->assertFields([
            'author' => 'Pirmas',
            'description' => 'Ilgai',
            'price_original' => null,
            'isbn' => '9786099520612',
        ], $parsed);
    }

    #[DataProvider('sparseProducts')]
    public function testASparsePageIsABookUnlessItIsKnownToBeSomethingElse(string $name, string $category, ?string $code, string $type): void
    {
        $parsed = Parser::parseProductPage($this->page([
            'name' => $name,
            'category_name' => $category,
            'features' => $code === null ? [] : [[
                'name' => 'ISBN / EAN',
                'value' => $code,
            ]],
        ]))->fields;

        self::assertSame($type, $parsed['type']);
        self::assertSame($type === 'book', $parsed['is_book_product']);
    }

    public static function sparseProducts(): Iterator
    {
        yield 'a book without any details' => ['Kasdienis Dao: darnaus gyvenimo menas', 'Filosofija', null, 'book'];
        yield 'a card set with a goods code' => ['Sidabriniai debesėliai', 'Psichologija', '4777000008638', 'non_book'];
        yield 'a film' => ['DVD Meistras', 'Kita', null, 'non_book'];
        yield 'a notebook' => ['Užrašinė ŽYDĖJIMAS KETURIOSE', 'Užrašinės', null, 'non_book'];
    }

    #[DataProvider('unreadablePages')]
    public function testAPageWithoutAProductIsNotABook(string $html): void
    {
        $parsed = Parser::parseProductPage($html)->fields;

        self::assertNull($parsed['title']);
        self::assertFalse($parsed['is_book_product']);
    }

    public static function unreadablePages(): Iterator
    {
        yield 'no product' => ['<html><body>404</body></html>'];
        yield 'broken json' => ['<div data-product="{"></div>'];
    }

    public function testTheSitemapLeadsOnlyToBooks(): void
    {
        $urls = Parser::parseSitemapUrls($this->fixture('sitemap.xml'));
        $pattern = Config::forShop('mintis')->urlIncludePattern();

        self::assertCount(5, $urls);
        self::assertSame(
            ['https://www.mintis.eu/kurkime-kartu/18-polimerinis-molis-17-lengvai-gyvendinam-projekt-9785417009853.html'],
            array_values(array_filter($urls, static fn (string $url): bool => preg_match('~' . $pattern . '~', $url) === 1)),
        );
    }

    public function testThereIsNoCategoryDiscovery(): void
    {
        self::assertSame([
            'products' => [],
            'total' => null,
        ], Parser::parseCategoryPage('<html></html>')->toArray());
    }

    /**
     * @param array<string, mixed> $product
     */
    private function page(array $product): string
    {
        return '<div data-product="' . htmlspecialchars((string) json_encode($product)) . '"></div>';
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
        return (string) file_get_contents(__DIR__ . '/../fixtures/mintis/' . $name);
    }
}
