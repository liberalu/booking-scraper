<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Vaga\Parser;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class VagaParserMarkupTest extends TestCase
{
    public function testSitemapUrlsAreTrimmedAndBlankOnesDropped(): void
    {
        self::assertSame(['https://vaga.lt/a'], Parser::parseSitemapUrls(
            '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            . "<url><loc>\n  https://vaga.lt/a\n</loc></url><url><loc> </loc></url></urlset>",
        ));
    }

    #[TestWith(['<span class="price-knygyne">24,39€</span>', '24.39'])]
    #[TestWith(['<span class="price-knygyne price-in-store">Knygyne: 18,71€</span>', '18.71'])]
    #[TestWith(['<div class="product-price-wrapper price-wrapper-knygyne"></div><b>18,71€</b>', null])]
    public function testTheStorePriceIsTheOriginalPrice(string $html, ?string $original): void
    {
        self::assertSame($original, Parser::parseProductPage($html)->fields['price_original'] ?? null);
    }

    #[DataProvider('notSitemaps')]
    public function testAnUnreadableSitemapHasNoUrlsAndLeavesLibxmlAsItWas(string $xml): void
    {
        $before = libxml_use_internal_errors(false);

        try {
            self::assertSame([], Parser::parseSitemapUrls($xml));
            self::assertFalse(libxml_use_internal_errors());
        } finally {
            libxml_use_internal_errors($before);
        }
    }

    /**
     * @return Iterator<string, array{string}>
     */
    public static function notSitemaps(): Iterator
    {
        yield 'empty' => [''];
        yield 'blank' => [" \n"];
        yield 'broken' => ['<urlset>'];
    }

    public function testReadsCardsOnlyFromTheListing(): void
    {
        $html = '<p class="name"><a href="https://vaga.lt/menu">Meniu</a></p>'
            . '<div class="product-item-container product-1"><p class="name"><a href=" https://vaga.lt/a ?page=2">Ir &amp; ar</a></p>'
            . '<p class="Autorius"> Ona &amp; Jonas </p><img data-src="https://vaga.lt/a.jpg?w=1&amp;h=2">'
            . '<p class="price">7,50€</p></div>Rodoma nuo 1 iki 1 iš 31';

        self::assertSame([
            'products' => [[
                'url' => 'https://vaga.lt/a',
                'title' => 'Ir & ar',
                'author' => 'Ona & Jonas',
                'price' => '7.50',
                'price_original' => null,
                'image_url' => 'https://vaga.lt/a.jpg?w=1&h=2',
            ]],
            'total' => 31,
        ], Parser::parseCategoryPage($html)->toArray());
    }

    public function testOneInvalidByteDoesNotLoseThePage(): void
    {
        self::assertSame([
            'products' => [],
            'total' => 31,
        ], Parser::parseCategoryPage("Rodoma nuo 1 iki 1 iš 31 \xC2")->toArray());

        $data = Parser::parseProductPage(
            $this->jsonLd([
                '@type' => 'Product',
                'name' => 'Knyga',
            ]) . "<div id=\"collapse-description\">Tekstas \xC2</div>",
        )->fields;
        self::assertSame(['Knyga', 'Tekstas ?'], [$data['title'], $data['description']]);
    }

    public function testAPageWithoutAProductHasNoTitleAndNoScore(): void
    {
        $data = Parser::parseProductPage('<p>404</p>')->fields;

        self::assertArrayHasKey('title', $data);
        self::assertNull($data['title']);
        self::assertFalse($data['is_book_product']);
        self::assertSame(0, $data['book_score']);
        self::assertSame([], $data['schema_types']);
    }

    /**
     * @param array<string, mixed> $product
     */
    #[DataProvider('structuredData')]
    public function testStructuredDataField(array $product, string $field, mixed $expected): void
    {
        self::assertSame($expected, Parser::parseProductPage($this->jsonLd([
            '@type' => 'Product',
            ...$product,
        ]))->fields[$field]);
    }

    /**
     * @return Iterator<string, array{array<string, mixed>, string, mixed}>
     */
    public static function structuredData(): Iterator
    {
        yield 'entities in the name' => [[
            'name' => 'Ir &amp; ar',
        ], 'title', 'Ir & ar'];
        yield 'missing name' => [[], 'title', null];
        yield 'typed as a book' => [[
            '@type' => 'Book',
            'name' => 'Knyga',
        ], 'title', 'Knyga'];
        yield 'several types' => [[
            '@type' => ['Product', 5, 'Book', 'Product'],
        ], 'schema_types', ['Book', 'Product']];
        yield 'no availability' => [[
            'offers' => [
                'price' => '9.99',
            ],
        ], 'in_stock', false];
        yield 'one image' => [[
            'image' => 'https://vaga.lt/a.jpg',
        ], 'image_url', 'https://vaga.lt/a.jpg'];
        yield 'image without an address' => [[
            'image' => '',
        ], 'image_url', null];
        yield 'image list' => [[
            'image' => ['https://vaga.lt/a.jpg', 'https://vaga.lt/b.jpg'],
        ], 'image_url', 'https://vaga.lt/a.jpg'];
        yield 'image object' => [[
            'image' => [
                '@type' => 'ImageObject',
                'url' => 'https://vaga.lt/a.jpg',
            ],
        ], 'image_url', 'https://vaga.lt/a.jpg'];
    }

    public function testBreadcrumbsWithoutANameAreSkipped(): void
    {
        self::assertSame(['Knygos & kita'], Parser::parseProductPage($this->jsonLd([
            '@type' => 'BreadcrumbList',
            'itemListElement' => [[
                'position' => 1,
            ], [
                'name' => '',
            ], [
                'name' => 'Knygos &amp; kita',
            ]],
        ]))->fields['categories']);
    }

    /**
     * @param array<string, string> $properties
     */
    #[DataProvider('properties')]
    public function testPropertyTable(array $properties, string $field, mixed $expected): void
    {
        $html = '';
        foreach ($properties as $label => $value) {
            $html .= "<span class=\"propery-title\">{$label}</span> <span class=\"propery-des\">{$value}</span>";
        }

        self::assertSame($expected, Parser::parseProductPage($html)->fields[$field]);
    }

    /**
     * @return Iterator<string, array{array<string, string>, string, mixed}>
     */
    public static function properties(): Iterator
    {
        yield 'padded label and value' => [[
            ' Vertėjas ' => ' Ona Onaitė ',
        ], 'translator', 'Ona Onaitė'];
        yield 'year' => [[
            'Metai' => '2022',
        ], 'year', 2022];
        yield 'year padded with an encoded space' => [[
            'Metai' => '2022&#32;',
        ], 'year', 2022];
        yield 'year range' => [[
            'Metai' => '2019-2020',
        ], 'year', null];
        yield 'approximate year' => [[
            'Metai' => 'apie 2019',
        ], 'year', null];
        yield 'missing year' => [[], 'year', null];
        yield 'duration makes an audiobook' => [[
            'Trukmė' => '10 val.',
            'Viršelis' => 'Kietas',
        ], 'format', 'audiobook'];
        yield 'zero duration does not' => [[
            'Trukmė' => '00:00',
            'Viršelis' => 'Kietas',
        ], 'format', 'hardcover'];
        yield 'pages alone make a book' => [[
            'Puslapiai' => '320',
        ], 'format', 'book'];
    }

    public function testTheStructuredIsbnWinsOverThePropertyTable(): void
    {
        $data = Parser::parseProductPage(
            $this->jsonLd([
                '@type' => 'Product',
                'isRelatedTo' => [
                    'isbn' => '9786094802966',
                ],
            ])
            . '<span class="propery-title">ISBN</span><span class="propery-des">9789986021234</span>',
        )->fields;

        self::assertSame('9786094802966', $data['isbn']);
    }

    public function testASpecialPriceReplacesTheStructuredOne(): void
    {
        $jsonLd = $this->jsonLd([
            '@type' => 'Product',
            'offers' => [
                'price' => '15.90',
            ],
        ]);

        self::assertSame('15.90', Parser::parseProductPage($jsonLd)->fields['price']);
        self::assertSame('12.50', Parser::parseProductPage(
            $jsonLd . '<span class="price-new special">12,50€</span>',
        )->fields['price']);
    }

    #[DataProvider('descriptions')]
    public function testDescription(string $html, string $expected): void
    {
        self::assertSame($expected, Parser::parseProductPage($html)->fields['description']);
    }

    /**
     * @return Iterator<string, array{string, string}>
     */
    public static function descriptions(): Iterator
    {
        yield 'upper-case tag' => ['<DIV ID="collapse-description"><p>Tekstas</p></DIV>', '<p>Tekstas</p>'];
        yield 'a less-than sign at the end' => ['<div id="collapse-description">kai x<y</div>', 'kai x<y'];
    }

    #[DataProvider('descriptionMarkup')]
    public function testOnlyPlainFormattingSurvivesInADescription(string $markup, string $expected): void
    {
        self::assertSame($expected, Parser::sanitizeDescriptionHtml($markup));
    }

    /**
     * @return Iterator<string, array{string, string}>
     */
    public static function descriptionMarkup(): Iterator
    {
        yield 'script' => ['a<script>alert(1)</script>b', 'ab'];
        yield 'style' => ['a<style>p{}</style>b', 'ab'];
        yield 'comment' => ['a<!-- pastaba -->b', 'ab'];
        yield 'upper-case tag with attributes' => ['<P class="x">a</P>', '<p>a</p>'];
        yield 'other tags' => ['<a href="#">a</a>', 'a'];
    }

    #[DataProvider('plannedDates')]
    public function testPlannedAvailabilityDate(string $html, ?string $expected): void
    {
        self::assertSame($expected, Parser::parseProductPage($html)->fields['planned_availability_date']);
    }

    /**
     * @return Iterator<string, array{string, string|null}>
     */
    public static function plannedDates(): Iterator
    {
        $preorder = '<div class="form-group isankstine"><div class="information-content"><span>Turėsime 2027-01-15</span></div></div>';

        yield 'none' => ['<span>Išleista 2020-01-01</span>', null];
        yield 'pre-order box' => [$preorder, '2027-01-15'];
        yield 'sentence elsewhere on the page' => [
            '<span>Išleista 2020-01-01</span><span>Planuojame turėti 2027-02-20</span><span>Planuojame turėti 2027-03-30</span>',
            '2027-02-20',
        ];
        yield 'pre-order box wins' => ['<span>Planuojame turėti 2027-02-20</span>' . $preorder, '2027-01-15'];
        yield 'no date in the sentence' => ['<span>Planuojame turėti greitai</span>', null];
    }

    #[DataProvider('ratings')]
    public function testRatingCountsTheFilledStars(string $html, ?float $expected): void
    {
        self::assertSame($expected, Parser::parseProductPage($html)->fields['rating']);
    }

    /**
     * @return Iterator<string, array{string, float|null}>
     */
    public static function ratings(): Iterator
    {
        $filled = '<span class="fa fa-stack"><i class="fa fa-star fa-stack-1x"></i></span>';
        $hollow = '<span class="fa fa-stack"><i class="fa fa-star-o fa-stack-1x"></i></span>';

        yield 'no box' => [$filled, null];
        yield 'box without stars' => ['<div class="rating-box"></div>', null];
        yield 'one star' => ['<div class="rating-box">' . $filled . $hollow . '</div>', 1.0];
        yield 'hollow stars only' => ['<div class="rating-box">' . $hollow . $hollow . '</div>', null];
        yield 'first box only' => [
            '<div class="rating-box">' . $filled . $filled . $hollow . '</div><div class="rating-box">' . $filled . '</div>',
            2.0,
        ];
    }

    #[DataProvider('reviewLinks')]
    public function testReviewCount(string $html, ?int $expected): void
    {
        self::assertSame($expected, Parser::parseProductPage($html)->fields['review_count']);
    }

    /**
     * @return Iterator<string, array{string, int|null}>
     */
    public static function reviewLinks(): Iterator
    {
        yield 'no link' => ['', null];
        yield 'count first' => ["<a class=\"reviews_button\">\n 12 komentaras(-ų)</a>", 12];
        yield 'a number that is not the count' => ['<a class="reviews_button">Rašyti komentarą (iki 500 ženklų)</a>', null];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function jsonLd(array $data): string
    {
        return '<script type="application/ld+json">' . json_encode($data, JSON_THROW_ON_ERROR) . '</script>';
    }
}
