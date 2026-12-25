<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Almalittera\Parser;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AlmalitteraParserDifferentialTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/almalittera';
    private const string GOLDEN = __DIR__ . '/../golden';

    public function testProductsJsonMatchesPython(): void
    {
        $this->assertMatchesGolden(
            'alma_category',
            Parser::parseCategoryPage(self::fixture('products_page.json'))->toArray(),
        );
    }

    public function testProductPageMatchesPython(): void
    {
        $this->assertMatchesGolden(
            'alma_product',
            Parser::parseProductPage(self::fixture('product_page.html'))->fields,
        );
    }

    public function testEbookPageMatchesPython(): void
    {
        $this->assertMatchesGolden(
            'alma_ebook',
            Parser::parseProductPage(self::fixture('ebook_page.html'))->fields,
        );
    }

    public function testNotebookPageMatchesPython(): void
    {

        $this->assertMatchesGolden(
            'alma_notebook',
            Parser::parseProductPage(self::fixture('notebook_page.html'))->fields,
        );
    }

    public function testTheNotebookIsClassifiedNonBook(): void
    {

        $result = Parser::parseProductPage(self::fixture('notebook_page.html'))->fields;

        self::assertSame('non_book', $result['type']);
        self::assertFalse($result['is_book_product']);
    }

    public function testTheEbookIsTypedFromItsTitle(): void
    {

        $result = Parser::parseProductPage(self::fixture('ebook_page.html'))->fields;

        self::assertSame('ebook', $result['type']);
        self::assertSame('ebook', $result['format']);
    }

    public function testMalformedProductsJsonYieldsNoProducts(): void
    {
        foreach (['not json', '{}', '{"products": "nope"}', ''] as $body) {
            self::assertSame(
                [
                    'products' => [],
                    'total' => null,
                ],
                Parser::parseCategoryPage($body)->toArray(),
            );
        }
    }

    public function testTotalIsNullBecauseShopifyExposesNoCount(): void
    {

        self::assertNull(Parser::parseCategoryPage(self::fixture('products_page.json'))->toArray()['total']);
    }

    #[DataProvider('shopifyTypes')]
    public function testTypeFromShopifyFields(mixed $productType, mixed $tags, string $expected): void
    {
        self::assertSame($expected, Parser::bookTypeFromShopify($productType, $tags));
    }

    public static function shopifyTypes(): Iterator
    {
        yield 'epub product_type' => ['EPUB', [], 'ebook'];
        yield 'lowercase epub' => ['epub', [], 'ebook'];
        yield 'epub via tag list' => ['', ['EPUB', 'NEW'], 'ebook'];
        yield 'epub via tag string' => ['', 'EPUB, NEW', 'ebook'];
        yield 'mp3 product_type' => ['MP3', [], 'audio'];
        yield 'audiobook product_type' => ['AUDIOBOOK', [], 'audio'];
        yield 'mp3 via tag' => ['', ['MP3'], 'audio'];
        yield 'blank means paper' => ['', [], 'book'];
        yield 'null means paper' => [null, null, 'book'];
        yield 'unknown type means paper' => ['HARDCOVER', [], 'book'];
        yield 'toys product_type' => ['Žaislai', [], 'non_book'];
        yield 'notebook via tag' => ['', ['Sąsiuviniai', 'Naujienos'], 'non_book'];
        yield 'puzzle product_type, any case' => ['dėlionės', [], 'non_book'];
        yield 'calendar via tag string' => ['', 'Kalendoriai, promo03', 'non_book'];
    }

    #[DataProvider('vendors')]
    public function testPlaceholderVendorsAreTreatedAsNoAuthor(mixed $vendor, ?string $expected): void
    {
        self::assertSame($expected, Parser::vendorToAuthor($vendor));
    }

    public static function vendors(): Iterator
    {
        yield 'real author' => ['Jane Doe', 'Jane Doe'];
        yield 'padded' => ['  Jane Doe  ', 'Jane Doe'];
        yield 'placeholder' => ['Nėra autoriaus', null];
        yield 'placeholder without diacritics' => ['Nera autoriaus', null];
        yield 'placeholder mixed case' => ['NĖRA AUTORIAUS', null];
        yield 'blank' => ['   ', null];
        yield 'not a string' => [null, null];
    }

    private function assertMatchesGolden(string $name, mixed $actual): void
    {
        $golden = json_decode(
            (string) file_get_contents(self::GOLDEN . "/{$name}.json"),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        self::assertSame(self::sorted($golden), self::sorted($actual));
    }

    private static function sorted(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $value = array_map([self::class, 'sorted'], $value);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(self::FIXTURES . '/' . $name);
    }
}
