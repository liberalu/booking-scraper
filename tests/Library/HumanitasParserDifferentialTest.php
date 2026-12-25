<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Humanitas\Parser;
use PHPUnit\Framework\TestCase;
use Tests\Support\Typed;

final class HumanitasParserDifferentialTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/humanitas';
    private const string GOLDEN = __DIR__ . '/../golden';

    public function testIndexPageUrlsMatchPython(): void
    {
        $this->assertMatchesGolden(
            'humanitas_index',
            Parser::parseSitemapUrls(self::fixture('index_page.html')),
        );
    }

    public function testCategoryCardsMatchPython(): void
    {
        $this->assertMatchesGolden(
            'humanitas_category',
            Parser::parseCategoryPage(self::fixture('index_page.html'))->toArray(),
        );
    }

    public function testProductPageMatchesPython(): void
    {
        $this->assertMatchesGolden(
            'humanitas_product',
            Parser::parseProductPage(self::fixture('product_with_book_info.html'))->fields,
        );
    }

    public function testAPageWithoutTheBookInfoBlockMatchesPython(): void
    {

        $this->assertMatchesGolden(
            'humanitas_product_bare',
            Parser::parseProductPage(self::fixture('product_without_book_info.html'))->fields,
        );
    }

    public function testParseIndexPageWrapsTheSameUrls(): void
    {
        $urls = Parser::parseSitemapUrls(self::fixture('index_page.html'));
        $wrapped = Parser::parseIndexPage(self::fixture('index_page.html'));

        self::assertSame(
            array_map(static fn (string $u): array => [
                'url' => $u,
            ], $urls),
            $wrapped,
        );
    }

    public function testThePaginationQueryIsStrippedFromCardUrls(): void
    {

        foreach (Parser::parseSitemapUrls(self::fixture('index_page.html')) as $url) {
            self::assertStringNotContainsString('cntnt01page', $url);
            self::assertStringNotContainsString('?', $url);
        }
    }

    public function testOnlyProductPathsAreAccepted(): void
    {
        $html = '<a class="book-item" href="/produktas/kategorija/knyga/">ok</a>'
            . '<a class="book-item" href="/kategorija/not-a-product/">no</a>'
            . '<a class="book-item" href="https://elsewhere.test/produktas/x/">no</a>';

        self::assertSame(
            ['https://www.humanitas.lt/produktas/kategorija/knyga'],
            Parser::parseSitemapUrls($html),
        );
    }

    public function testTheInlineOutOfStockScriptVariableIsNotAStockSignal(): void
    {

        $html = "<script>var out_of_stock = 'Likutis nepakankamas';</script>"
            . '<div class="cart-container"><div class="cart-price">'
            . '<div class="price-container"><div class="discount">14.25 €</div>'
            . '<div class="price">15.00 €</div></div></div></div></div></div>';

        $result = Parser::parseProductPage($html)->fields;

        self::assertTrue($result['in_stock']);
        self::assertSame('14.25', $result['price']);
        self::assertSame('15.00', $result['price_original']);
    }

    public function testAHiddenPriceBlockMeansOutOfStock(): void
    {
        $result = Parser::parseProductPage('<div class="cart-price price-hidden" data-cart-price=""></div>')->fields;

        self::assertFalse($result['in_stock']);
    }

    public function testADisabledCartButtonMeansOutOfStock(): void
    {
        $result = Parser::parseProductPage(
            '<a href="#" class="ext_button orange-style uppercase disabled">į krepšelį</a>',
        )->fields;

        self::assertFalse($result['in_stock']);
    }

    public function testAPricedButUnbuyableListingIsOutOfStock(): void
    {

        $result = Parser::parseProductPage(
            '<div class="cart-price"><div class="label">Kaina:</div></div>',
        )->fields;

        self::assertFalse($result['in_stock']);
    }

    public function testDimensionsInTheFormatFieldDoNotBecomeAFormat(): void
    {

        foreach (['240 x 202', '9.25×7.5', '23,5x18 cm.', '170 × 230 mm'] as $dimension) {
            $result = Parser::parseProductPage(
                '<div class="book-info"><b>Formatas:</b> ' . $dimension . ' <br></div>',
            )->fields;

            self::assertNull($result['format'], "dimensions leaked as format: {$dimension}");
            self::assertNull($result['cover_type']);
            self::assertSame($dimension, Typed::array($result['properties'])['dimensions'] ?? null);
        }
    }

    public function testARealBindingBecomesTheFormat(): void
    {
        $result = Parser::parseProductPage(
            '<div class="book-info"><b>Formatas:</b> Kieti viršeliai <br></div>',
        )->fields;

        self::assertSame('hardcover', $result['format']);
        self::assertSame('Kieti viršeliai', $result['cover_type']);
    }

    public function testTheEmptySelectorPlaceholderIsIgnored(): void
    {
        $result = Parser::parseProductPage(
            '<div class="book-info"><b>Formatas:</b> pasirinkite <br></div>',
        )->fields;

        self::assertNull($result['format']);
        self::assertNull($result['cover_type']);
    }

    public function testANonLithuanianBookIsBlocked(): void
    {

        $result = Parser::parseProductPage(
            '<meta property="og:title" content="Some English Book"/>'
            . '<div class="book-info"><b>ISBN:</b> 9786094802966 <br>'
            . '<b>Autorius:</b> An Author <br>'
            . '<b>Leidinio kalba:</b> Anglų <br></div>',
        )->fields;

        self::assertFalse($result['is_book_product']);
        self::assertGreaterThan(0, $result['book_score'], 'score should still reflect the signals');
        self::assertContains(
            'blocked_non_lt_language',
            array_column(Typed::array($result['book_score_reasons']), 'key'),
        );
    }

    public function testAMissingLanguageLetsTheBookThrough(): void
    {

        $result = Parser::parseProductPage(
            '<meta property="og:title" content="Lietuviška knyga"/>'
            . '<div class="book-info"><b>ISBN:</b> 9786094802966 <br>'
            . '<b>Autorius:</b> An Author <br>'
            . '<b>Leidimo metai:</b> 2022 <br></div>',
        )->fields;

        self::assertTrue($result['is_book_product']);
    }

    public function testLithuanianPassesTheGate(): void
    {
        $result = Parser::parseProductPage(self::fixture('product_with_book_info.html'))->fields;

        self::assertTrue($result['is_book_product']);
        self::assertSame('Lietuvių', Typed::array($result['properties'])['language']);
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
