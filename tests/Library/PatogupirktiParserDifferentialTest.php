<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Patogupirkti\Parser;
use PHPUnit\Framework\TestCase;
use Tests\Support\Typed;

final class PatogupirktiParserDifferentialTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/patogupirkti';
    private const string GOLDEN = __DIR__ . '/../golden';

    public function testCategoryPageMatchesPython(): void
    {
        $category = Parser::parseCategoryPage(self::fixture('category_page.html'))->toArray();
        foreach ($category['products'] as &$product) {
            // These fields were added after the Python output was recorded.
            if (is_array($product['properties'] ?? null)) {
                unset($product['properties']['availability_status'], $product['properties']['availability_text']);
            }
        }
        unset($product);

        $this->assertMatchesGolden('patogu_category', $category);
    }

    public function testProductPageMatchesPython(): void
    {
        $this->assertMatchesGolden(
            'patogu_product',
            Parser::parseProductPage(self::fixture('product_page.html'))->fields,
        );
    }

    public function testAlternateProductTemplateMatchesPython(): void
    {
        $this->assertMatchesGolden(
            'patogu_product_alt',
            Parser::parseProductPage(self::fixture('product_page_alt.html'))->fields,
        );
    }

    public function testUrlsetSitemapMatchesPython(): void
    {
        $this->assertMatchesGolden(
            'patogu_sitemap',
            Parser::parseSitemapUrls(self::fixture('sitemap_product.xml')),
        );
    }

    public function testASitemapIndexRecursesOnlyIntoProductChildren(): void
    {

        $fetched = [];
        $urls = Parser::parseSitemapUrls(
            self::fixture('sitemap_index.xml'),
            function (string $url) use (&$fetched): string {
                $fetched[] = $url;

                return self::fixture('sitemap_product.xml');
            },
        );

        self::assertNotEmpty($fetched, 'the index should have been followed');
        foreach ($fetched as $url) {
            self::assertStringContainsString('sitemap_product', $url);
        }
        self::assertNotEmpty($urls);
    }

    public function testASitemapIndexWithoutAFetcherYieldsNothing(): void
    {

        self::assertSame([], Parser::parseSitemapUrls(self::fixture('sitemap_index.xml')));
    }

    public function testMalformedXmlYieldsNoUrls(): void
    {
        self::assertSame([], Parser::parseSitemapUrls('<not-xml'));
        self::assertSame([], Parser::parseSitemapUrls(''));
    }

    public function testDiscountedCardsCarryBothPrices(): void
    {
        $products = Parser::parseCategoryPage(self::fixture('category_page.html'))->toArray()['products'];

        $discounted = array_values(array_filter(
            $products,
            static fn (array $p): bool => $p['price_original'] !== null,
        ));
        self::assertNotEmpty($discounted, 'fixture should contain a discounted card');

        foreach ($discounted as $product) {

            self::assertLessThan(
                (float) Typed::string($product['price_original']),
                (float) Typed::string($product['price']),
                'discount inverted for ' . Typed::string($product['url']),
            );
        }
    }

    public function testEveryCardKeepsItsMagentoId(): void
    {

        foreach (Parser::parseCategoryPage(self::fixture('category_page.html'))->toArray()['products'] as $product) {
            $properties = Typed::array($product['properties']);
            self::assertArrayHasKey('magento_id', $properties);
            self::assertMatchesRegularExpression('/^\d+$/', Typed::string($properties['magento_id']));
        }
    }

    public function testTotalIsNullSoPaginationChains(): void
    {
        self::assertNull(Parser::parseCategoryPage(self::fixture('category_page.html'))->toArray()['total']);
    }

    public function testTheBreadcrumbRootAndProductLeafAreDropped(): void
    {

        $categories = Typed::strings(Parser::parseProductPage(self::fixture('product_page.html'))->fields['categories']);

        foreach ($categories as $category) {
            self::assertNotSame('pirmas', mb_strtolower($category, 'UTF-8'));
        }
        self::assertNotContains('Pelynų medus. Mano istorija', $categories);
    }

    public function testTheSkuIsTheMagentoProductIdNotTheIsbn(): void
    {
        $result = Parser::parseProductPage(self::fixture('product_page.html'))->fields;

        self::assertNotNull($result['isbn']);
        self::assertSame('60649', $result['sku']);
        self::assertNotSame($result['isbn'], $result['sku'], 'two listings of one ISBN must not share a SKU');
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
