<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Humanitas\Parser;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HumanitasParserMarkupTest extends TestCase
{
    private const string PRODUCTS = 'https://www.humanitas.lt/produktas/';

    public function testReadsEveryCardFromItsOwnMarkup(): void
    {
        $html = '<a class="book-item" href="/produktas/a/"><div class="title">Pirma</div>'
            . '<div class="author">Ona Onaitė</div><img src="/a.jpg">'
            . '<div class="price-container"><div class="discount">1 015,10 €</div><div class="price">1 115,90 €</div></div></a>'
            . '<a class="book-item" href="/kategorija/b/"><div class="title">Ne prekė</div></a>'
            . '<a class="book-item" href="/produktas/c/"></a>'
            . '<a class="book-item" href="/produktas/d/"><div class="title">Paskutinė</div><div class="price">7,00 €</div></a>';

        self::assertSame([
            'products' => [
                [
                    'url' => self::PRODUCTS . 'a',
                    'title' => 'Pirma',
                    'author' => 'Ona Onaitė',
                    'price' => '1015.10',
                    'price_original' => '1115.90',
                    'image_url' => '/a.jpg',
                    'in_stock' => true,
                ],
                [
                    'url' => self::PRODUCTS . 'c',
                ],
                [
                    'url' => self::PRODUCTS . 'd',
                    'title' => 'Paskutinė',
                    'author' => null,
                    'price' => '7.00',
                    'price_original' => null,
                    'image_url' => null,
                    'in_stock' => true,
                ],
            ],
            'total' => null,
        ], Parser::parseCategoryPage($html)->toArray());
    }

    public function testKeepsTheFirstOfTwoCardsForOneProduct(): void
    {
        $products = Parser::parseCategoryPage(
            '<a class="book-item" href="/produktas/a/"><div class="title">Pirma</div></a>'
            . '<a class="book-item" href="/produktas/b/"><div class="title">Kita</div></a>'
            . '<a class="book-item" href="/produktas/a/?page=2"><div class="title">Pakartota</div></a>',
        )->toArray()['products'];

        self::assertSame(['Pirma', 'Kita'], array_column($products, 'title'));
    }

    /**
     * @param array{string, string|null} $expected
     */
    #[DataProvider('cardPrices')]
    public function testCardPricesComeFromTheTextNotTheAttributes(string $markup, array $expected): void
    {
        $product = Parser::parseCategoryPage(
            '<a class="book-item" href="/produktas/a/"><div class="title">T</div>' . $markup . '</a>',
        )->toArray()['products'][0];

        self::assertSame($expected, [$product['price'] ?? null, $product['price_original'] ?? null]);
    }

    /**
     * @return Iterator<string, array{string, array{string, string|null}}>
     */
    public static function cardPrices(): Iterator
    {
        yield 'discounted' => [
            '<div class="price-container"><div class="discount" data-was="99,00 €">15,10 €</div><div class="price">15,90 €</div></div>',
            ['15.10', '15.90'],
        ];
        yield 'single' => ['<div class="price" data-was="99,00 €">15,10 €</div>', ['15.10', null]];
    }

    #[DataProvider('hrefs')]
    public function testProductUrlsAreCanonical(string $href): void
    {
        self::assertSame(
            [self::PRODUCTS . 'x'],
            Parser::parseSitemapUrls('<a class="book-item" href="' . $href . '">x</a>'),
        );
    }

    /**
     * @return Iterator<string, array{string}>
     */
    public static function hrefs(): Iterator
    {
        yield 'query' => ['/produktas/x/?a=1'];
        yield 'fragment' => ['/produktas/x/#top'];
        yield 'fragment containing a question mark' => ['/produktas/x/#top?a=1'];
        yield 'surrounding whitespace' => [' /produktas/x/ '];
        yield 'protocol relative' => ['//www.humanitas.lt/produktas/x/'];
    }

    #[DataProvider('titles')]
    public function testTitle(string $html, ?string $expected): void
    {
        self::assertSame($expected, Parser::parseProductPage($html)->fields['title']);
    }

    /**
     * @return Iterator<string, array{string, string|null}>
     */
    public static function titles(): Iterator
    {
        yield 'none' => ['', null];
        yield 'document title without the shop name' => ["<title>\n Knyga - Humanitas\n</title>", 'Knyga'];
        yield 'upper-case tag' => ['<TITLE>Knyga</TITLE>', 'Knyga'];
        yield 'og:title wins' => [
            '<title>Dokumentas - Humanitas</title><meta property="og:title" content="Knyga">',
            'Knyga',
        ];
        yield 'entities' => ['<title>&quot;Knyga&quot; &amp; kita</title>', '"Knyga" & kita'];
    }

    #[DataProvider('bookInfo')]
    public function testBookInfo(string $rows, string $field, mixed $expected): void
    {
        self::assertSame($expected, $this->withBookInfo($rows)[$field] ?? null);
    }

    /**
     * @return Iterator<string, array{string, string, mixed}>
     */
    public static function bookInfo(): Iterator
    {
        yield 'last row without a break' => ['<b>Autorius:</b> Ona<br><b>Leidimo metai:</b> 2020', 'year', 2020];
        yield 'rows without breaks' => ['<b>Autorius:</b> Ona <b>Leidimo metai:</b> 2020<br>', 'year', 2020];
        yield 'publisher named twice' => [
            '<b>Leidykla:</b> Antra <br><b>Leidėjas:</b> Pirmas <br>', 'publisher', 'Pirmas',
        ];
        yield 'publisher under its other label' => ['<b>Leidykla:</b> Antra <br>', 'publisher', 'Antra'];
        yield 'colon written as an entity' => ['<b>Autorius &#58;</b> Ona Onaitė <br>', 'author', 'Ona Onaitė'];
        yield 'blank value' => ['<b>Autorius:</b> &nbsp; <br>', 'author', null];
        yield 'year' => ['<b>Leidimo metai:</b> 2022 <br>', 'year', 2022];
        yield 'year range' => ['<b>Leidimo metai:</b> 2019-2020 <br>', 'year', null];
        yield 'approximate year' => ['<b>Leidimo metai:</b> apie 2019 <br>', 'year', null];
        yield 'binding followed by dimensions' => [
            '<b>Formatas:</b> Kieti viršeliai, 17x24 <br>', 'cover_type', 'Kieti viršeliai, 17x24',
        ];
        yield 'placeholder in capitals' => ['<b>Formatas:</b> PASIRINKITE <br>', 'cover_type', null];
        yield 'placeholder with a compatibility letter' => [
            "<b>Formatas:</b> PASIRIN\u{212A}ITE <br>", 'cover_type', null,
        ];
    }

    public function testTheLanguageGateIsRecordedAsAReasonWithoutPoints(): void
    {
        $reasons = $this->withBookInfo('<b>Leidinio kalba:</b> Anglų <br>')['book_score_reasons'];

        self::assertIsArray($reasons);
        self::assertSame([
            'key' => 'blocked_non_lt_language',
            'points' => 0,
            'language' => 'Anglų',
        ], end($reasons));
    }

    #[DataProvider('books')]
    public function testWhatCountsAsABook(string $rows, bool $isBook): void
    {
        $fields = $this->withBookInfo($rows);

        self::assertSame($isBook, $fields['is_book_product']);
        if ($isBook) {
            self::assertSame('book', $fields['type']);
        }
    }

    /**
     * @return Iterator<string, array{string, bool}>
     */
    public static function books(): Iterator
    {
        $isbn = '<b>ISBN:</b> 9786099570587 <br>';
        $pages = '<b>Puslapių skaičius:</b> 252 <br>';

        yield 'bilingual' => [$isbn . '<b>Leidinio kalba:</b> Lietuvių-anglų <br>', true];
        yield 'foreign' => [$isbn . $pages . '<b>Leidinio kalba:</b> Anglų <br>', false];
        yield 'serial without an ISBN or author' => ['<b>ISBN:</b> 261720219 <br>' . $pages . '<b>Leidinio kalba:</b> Lietuvių <br>', true];
        yield 'game without pages' => ['<b>ISBN:</b> 4779050140610 <br><b>Leidinio kalba:</b> Lietuvių <br>', false];
        yield 'foreign notebook' => [$pages . '<b>Leidinio kalba:</b> Anglų <br>', false];
        yield 'pages in an unknown language' => [$pages, false];
    }

    public function testGoodsWithPagesAreNotABook(): void
    {
        $fields = Parser::parseProductPage(
            '<meta property="og:title" content="Stalo žaidimas"><div class="book-info"><b>Puslapių skaičius:</b> 8 <br><b>Leidinio kalba:</b> Lietuvių <br></div>',
        )->fields;

        self::assertFalse($fields['is_book_product']);
    }

    /**
     * @param array{string|null, string|null, bool} $expected
     */
    #[DataProvider('prices')]
    public function testPriceAndStock(string $html, array $expected): void
    {
        $data = Parser::parseProductPage($html)->fields;

        self::assertSame($expected, [$data['price'], $data['price_original'], $data['in_stock']]);
    }

    /**
     * @return Iterator<string, array{string, array{string|null, string|null, bool}}>
     */
    public static function prices(): Iterator
    {
        $related = '<div class="price-container"><div class="discount">1,00 €</div><div class="price">2,00 €</div></div>';
        $cart = "<div class=\"cart-container\">\n<div class=\"cart-price\"><div class=\"price-container\">"
            . '<div class="discount">15,10 €</div><div class="price">15,90 €</div></div></div></div>';

        yield 'a related product before the cart' => [$related . $cart, ['15.10', '15.90', true]];
        yield 'upper-case cart tag' => [
            $related . str_replace('<div class="cart-container"', '<DIV class="cart-container"', $cart),
            ['15.10', '15.90', true],
        ];
        yield 'the saving shown before the price' => [
            '<div class="price-container"><span>Sutaupote 3,00 €</span><div class="discount">12,00 €</div><div class="price">15,00 €</div></div>',
            ['12.00', '15.00', true],
        ];
        yield 'single price' => [
            '<div class="cart-price"><div class="label">Kaina:</div> 12,50 €</div>', ['12.50', null, true],
        ];
        yield 'single price next to the full price' => [
            '<div class="full-price"><div class="label">Pilna kaina:</div> 15,90 €</div>'
            . '<div class="cart-price"><div class="label">Kaina:</div> 12,50 €</div>',
            ['12.50', '15.90', true],
        ];
        yield 'amounts inside the labels' => [
            '<div class="full-price"><div class="label">Kaina be 5,00 € nuolaidos:</div> 15,90 €</div>'
            . '<div class="cart-price"><div class="label">Sutaupote 3,40 €:</div> 12,50 €</div>',
            ['12.50', '15.90', true],
        ];
        yield 'full price only' => [
            '<div class="full-price"><div class="label">Pilna kaina:</div> 15,90 €</div>', ['15.90', '15.90', true],
        ];
        yield 'discount pair next to a different full price' => [
            '<div class="full-price"><div class="label">Pilna kaina:</div> 19,90 €</div>' . $cart,
            ['15.10', '15.90', true],
        ];
        yield 'hidden price block inside a script template' => [
            '<script>var t = \'<div class="cart-price price-hidden"></div>\';</script>', [null, null, true],
        ];
        yield 'empty cart next to a price outside it' => [
            str_repeat(' ', 40) . '<p>9,99 €</p><div class="cart-price"></div>' . str_repeat(' ', 600) . '<p>8,88 €</p>',
            ['8.88', null, false],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function withBookInfo(string $rows): array
    {
        return Parser::parseProductPage(
            '<meta property="og:title" content="Knyga"><div class="book-info">' . $rows . '</div>',
        )->fields;
    }
}
