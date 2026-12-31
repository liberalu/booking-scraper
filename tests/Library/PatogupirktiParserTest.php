<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Patogupirkti\Parser;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PatogupirktiParserTest extends TestCase
{
    private const string CARD_URL = 'https://www.patogupirkti.lt/knyga/tyla.html';

    public function testASitemapIndexCollectsEveryUrlOfEveryProductChild(): void
    {
        $children = [
            'https://www.patogupirkti.lt/sitemap_product_1.xml' => ['https://www.patogupirkti.lt/knyga/a.html', 'https://www.patogupirkti.lt/knyga/b.html'],
            'https://www.patogupirkti.lt/sitemap_product_2.xml' => ['https://www.patogupirkti.lt/knyga/c.html', 'https://www.patogupirkti.lt/knyga/d.html'],
        ];

        $urls = Parser::parseSitemapUrls(
            self::sitemap('sitemapindex', 'sitemap', array_keys($children)),
            static fn (string $url): string => self::sitemap('urlset', 'url', $children[$url] ?? []),
        );

        self::assertSame(array_merge(...array_values($children)), $urls);
    }

    #[DataProvider('unreadableSitemaps')]
    public function testUnreadableSitemapsYieldNothing(string $xml): void
    {
        self::assertSame([], Parser::parseSitemapUrls($xml));
    }

    public static function unreadableSitemaps(): Iterator
    {
        yield 'whitespace' => [" \n"];
        yield 'truncated' => ['<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://www.patogupirkti.lt/knyga/a.html</loc>'];
    }

    public function testParsingASitemapRestoresLibxmlErrorHandling(): void
    {
        $original = libxml_use_internal_errors(false);

        try {
            Parser::parseSitemapUrls('<not-xml');

            self::assertFalse(libxml_use_internal_errors());
        } finally {
            libxml_use_internal_errors($original);
        }
    }

    /**
     * @param array<string, mixed> $tracking
     * @param array<string, mixed> $expected
     */
    #[DataProvider('cards')]
    public function testReadsACard(array $tracking, string $markup, array $expected): void
    {
        $products = Parser::parseCategoryPage($this->card(self::CARD_URL, [
            'name' => 'Tyla',
            ...$tracking,
        ], $markup))->toArray()['products'];

        self::assertCount(1, $products);
        $this->assertFields($expected, $products[0]);
    }

    public static function cards(): Iterator
    {
        yield 'price only in the tracking data' => [[
            'price' => '1 015,39 €',
        ], '', [
            'price' => '1015.39',
            'price_original' => null,
        ]];
        yield 'old price wins over the tracking data' => [[
            'price' => '15.39',
        ], '<strong class="old-price">12,99 €</strong>', [
            'price' => '12.99',
            'price_original' => null,
        ]];
        yield 'numeric tracking price' => [[
            'price' => 15,
        ], '', [
            'price' => '15',
        ]];
        yield 'zero tracking price is no price' => [[
            'price' => '0.00',
        ], '', [
            'price' => null,
        ]];
        yield 'unreadable tracking price' => [[
            'price' => 'nuo 5',
        ], '', [
            'price' => null,
        ]];
        yield 'the shown price wins over the tracking data' => [[
            'price' => '15.39',
        ], '<div class="new-price">12,00 €</div>', [
            'price' => '12.00',
            'price_original' => null,
        ]];
        yield 'bare card' => [[], '', [
            'title' => 'Tyla',
            'in_stock' => true,
            'categories' => [],
            'properties' => [
                'magento_id' => '7',
            ],
        ]];
        yield 'price comes from the element, not from its tooltip' => [
            [],
            '<div class="new-price" title="Kaina knygyne 11,99 €">8,99 €</div>'
            . '<strong class="old-price" title="Mažiausia kaina 7,49 €">12,99 €</strong>',
            [
                'price' => '8.99',
                'price_original' => '12.99',
            ],
        ];
        yield 'registered price beside the price without registration' => [
            [
                'price' => '15.78',
            ],
            '<div class="price-wrapper"><div class="pp-price pp-price--card">'
            . '<div class="pp-price__row"><span class="pp-price__main">15,78&nbsp;'
            . '<span class="currency-symbol notranslate">€</span></span></div>'
            . '<div class="pp-price__regular">Be registracijos 25,29&nbsp;'
            . '<span class="currency-symbol notranslate">€</span></div></div></div>'
            . "<div class=\"instock stock-status font-10\">\nTurime sandėlyje\n</div>",
            [
                'price' => '15.78',
                'price_original' => '25.29',
                'price_without_registration' => '25.29',
                'in_stock' => true,
                'properties' => [
                    'magento_id' => '7',
                    'availability_status' => 'in_stock',
                    'availability_text' => 'Turime sandėlyje',
                ],
            ],
        ];
        yield 'shipping later is distinct from being unavailable' => [
            [],
            "<div class=\"outstock stock-status font-10\">\nIšsiųsime per 3-6 d. d.\n</div>",
            [
                'in_stock' => false,
                'properties' => [
                    'magento_id' => '7',
                    'availability_status' => 'ships_later',
                    'availability_text' => 'Išsiųsime per 3-6 d. d.',
                ],
            ],
        ];
        yield 'expected stock keeps the announced date in its label' => [
            [],
            '<div class="outstock stock-status font-10">'
            . 'Planuojame turėti:&nbsp;<span class="semibold">2027-01-18</span></div>',
            [
                'in_stock' => false,
                'properties' => [
                    'magento_id' => '7',
                    'availability_status' => 'expected',
                    'availability_text' => 'Planuojame turėti: 2027-01-18',
                ],
            ],
        ];
        yield 'stock label in capitals' => [
            [],
            '<div class="outstock stock-status">IŠSIŲSIME PER 3 d. d.</div>',
            [
                'properties' => [
                    'magento_id' => '7',
                    'availability_status' => 'ships_later',
                    'availability_text' => 'IŠSIŲSIME PER 3 d. d.',
                ],
            ],
        ];
        yield 'out of stock without a promise' => [[], '<div class="outstock stock-status"></div>', [
            'in_stock' => false,
            'properties' => [
                'magento_id' => '7',
                'availability_status' => 'out_of_stock',
            ],
        ]];
        yield 'a regular price that is not the one without registration' => [
            [
                'price' => '9.99',
            ],
            '<div class="pp-price__regular">Kaina knygyne 12,99 €</div>',
            [
                'price' => '9.99',
                'price_original' => null,
            ],
        ];
        yield 'stock class in another case' => [[], '<div class="InStock stock-status"></div>', [
            'in_stock' => true,
        ]];
        yield 'not for sale' => [[], '<span>Neparduodama</span>', [
            'in_stock' => false,
            'properties' => [
                'magento_id' => '7',
                'availability_status' => 'out_of_stock',
            ],
        ]];
        yield 'numeric title' => [[
            'name' => 1984,
        ], '', [
            'title' => '1984',
        ]];
        yield 'decimal title' => [[
            'name' => 9.5,
        ], '', [
            'title' => '9.5',
        ]];
        yield 'brand of the wrong type' => [[
            'brand' => true,
        ], '', [
            'author' => null,
        ]];
        yield 'padded variant and category' => [
            [
                'variant' => ' Kieti viršeliai ',
                'category' => ' Romanai ',
            ],
            '',
            [
                'categories' => ['Romanai'],
                'properties' => [
                    'magento_id' => '7',
                    'variant_raw' => 'Kieti viršeliai',
                ],
            ],
        ];
        yield 'blank variant and category' => [
            [
                'variant' => ' ',
                'category' => ' ',
            ],
            '',
            [
                'categories' => [],
                'properties' => [
                    'magento_id' => '7',
                ],
            ],
        ];
        yield 'variant and category of the wrong type' => [
            [
                'variant' => 5,
                'category' => 5,
            ],
            '',
            [
                'categories' => [],
                'properties' => [
                    'magento_id' => '7',
                ],
            ],
        ];
    }

    public function testARepeatedCardIsListedOnce(): void
    {
        $other = 'https://www.patogupirkti.lt/knyga/kita.html';
        $products = Parser::parseCategoryPage(
            $this->card(self::CARD_URL, [
                'name' => 'Tyla',
            ])
            . $this->card(self::CARD_URL, [
                'name' => 'Tyla (reklama)',
            ])
            . $this->card($other, [
                'name' => 'Kita',
            ]),
        )->toArray()['products'];

        self::assertSame(['Tyla', 'Kita'], array_column($products, 'title'));
        self::assertSame([self::CARD_URL, $other], array_column($products, 'url'));
    }

    public function testCategoryCardsUseTheirOwnTrackingAndSoldOutOverridesPrices(): void
    {
        $products = Parser::parseCategoryPage(<<<'HTML'
            <script>var product_tracking_data_71 = {"name":"Mažoji sesutė","price":"12.99"};</script>
            <div class="product" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">
                <a href="https://www.patogupirkti.lt/knyga/mazoji-sesute.html" onclick="trackProductClick(product_tracking_data_71)">Mažoji sesutė</a>
                <div class="price-wrapper"><p class="color-orange bold">
                    Išparduota
                </p></div>
            </div>
            <script>var product_tracking_data_72 = {"name":"Klanas","price":"26.29"};</script>
            <div class="product" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">
                <a href="https://www.patogupirkti.lt/knyga/klanas.html" onclick="trackProductClick(product_tracking_data_72)">Klanas</a>
                <div class="price-wrapper"><div class="pp-price__regular">Be registracijos 26,29&nbsp;€</div></div>
                <div class="outstock stock-status font-10">Planuojame turėti: <span>2027-01-26</span></div>
            </div>
            HTML)->toArray()['products'];

        self::assertCount(2, $products);
        $this->assertFields([
            'title' => 'Mažoji sesutė',
            'price' => null,
            'price_original' => null,
            'in_stock' => false,
            'properties' => [
                'magento_id' => '71',
                'availability_status' => 'out_of_stock',
                'availability_text' => 'Išparduota',
            ],
        ], $products[0]);
        $this->assertFields([
            'title' => 'Klanas',
            'price' => '26.29',
            'in_stock' => false,
            'properties' => [
                'magento_id' => '72',
                'availability_status' => 'expected',
                'availability_text' => 'Planuojame turėti: 2027-01-26',
            ],
        ], $products[1]);
    }

    public function testACardPrefersItsOwnTrackingAndThenTheFirstOnThePage(): void
    {
        $card = static fn (string $slug, string $own): string => '<div class="product">'
            . "<a href=\"https://www.patogupirkti.lt/knyga/{$slug}.html\" onclick=\"trackProductClick(product_tracking_data_7)\"></a>{$own}</div>";

        $products = Parser::parseCategoryPage(
            '<script>var product_tracking_data_7 = {"name":"Pirmas"};</script>'
            . $card('be-savo', '')
            . $card('su-savo', '<script>var product_tracking_data_7 = {"name":"Savas"};</script>'),
        )->toArray()['products'];

        self::assertSame(['Pirmas', 'Savas'], array_column($products, 'title'));
    }

    public function testEnglishCategoryCardsReadTitlesWhenTrackingHasNoName(): void
    {
        $products = Parser::parseCategoryPage(<<<'HTML'
            <div class="product">
                <script>var product_tracking_data_73 = [];</script>
                <h5><a href="https://www.patogupirkti.lt/knyga/from-blood-and-ash.html" onclick="trackProductClick(product_tracking_data_73)">From Blood &amp; Ash</a></h5>
                <div class="price-wrapper"><div class="pp-price__regular">Be registracijos 26,29&nbsp;€</div></div>
                <div class="instock stock-status font-10">Turime sandėlyje</div>
            </div>
            <script>var product_tracking_data_74 = {"quantity":"1"};</script>
            <div class="product" itemprop="itemListElement">
                <h5><a href="https://www.patogupirkti.lt/knyga/another-book.html" onclick="trackProductClick(product_tracking_data_74)">Another Book</a></h5>
                <div class="price-wrapper"><p class="color-orange bold">Išparduota</p></div>
            </div>
            HTML)->toArray()['products'];

        self::assertCount(2, $products);
        $this->assertFields([
            'title' => 'From Blood & Ash',
            'price' => '26.29',
            'price_without_registration' => '26.29',
            'in_stock' => true,
        ], $products[0]);
        $this->assertFields([
            'title' => 'Another Book',
            'price' => null,
            'in_stock' => false,
        ], $products[1]);
        self::assertArrayNotHasKey('price_without_registration', $products[1]);
    }

    public function testMarkupBeforeTheFirstCardIsNoProduct(): void
    {
        $banner = '<a href="https://www.patogupirkti.lt/knyga/reklama.html"></a>'
            . '<script>var product_tracking_data_1 = {"name":"Reklama"};</script>';

        $products = Parser::parseCategoryPage($banner . $this->card(self::CARD_URL, [
            'name' => 'Tyla',
        ]))->toArray()['products'];

        self::assertSame(['Tyla'], array_column($products, 'title'));
    }

    public function testAPageWithoutProductDataYieldsAnEmptyItem(): void
    {
        self::assertSame(
            [
                'title' => null,
                'description' => null,
                'price' => null,
                'price_original' => null,
                'in_stock' => null,
                'isbn' => null,
                'sku' => null,
                'publisher' => null,
                'image_url' => null,
                'categories' => [],
                'year' => null,
                'pages' => null,
                'author' => null,
                'cover_type' => null,
                'format' => null,
                'duration' => null,
                'narrator' => null,
                'translator' => null,
                'schema_types' => [],
                'is_book_product' => false,
                'book_score' => 0,
                'book_score_reasons' => [[
                    'key' => 'no_title',
                    'points' => 0,
                ]],
                'type' => 'non_book',
                'planned_availability_date' => null,
                'rating' => null,
                'review_count' => null,
            ],
            Parser::parseProductPage('<html><body></body></html>')->fields,
        );
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('productPages')]
    public function testReadsAProductPage(string $html, array $expected): void
    {
        $this->assertFields($expected, Parser::parseProductPage($html)->fields);
    }

    public static function productPages(): Iterator
    {
        yield 'availability as a schema.org link' => [
            '<link itemprop="availability" href="https://schema.org/InStock">',
            [
                'in_stock' => true,
            ],
        ];
        yield 'sold out text wins over an available link' => [
            '<span itemprop="availability" href="https://schema.org/InStock">OutOfStock</span>',
            [
                'in_stock' => false,
            ],
        ];
        yield 'sold out as a schema.org link' => [
            '<link itemprop="availability" href="https://schema.org/OutOfStock">',
            [
                'in_stock' => false,
            ],
        ];
        yield 'availability that only ends like InStock' => [
            '<span itemprop="availability">NotInStock</span>',
            [
                'in_stock' => false,
            ],
        ];
        yield 'availability in lower case' => [
            '<span itemprop="availability">instock</span>',
            [
                'in_stock' => true,
            ],
        ];
        $ogTitle = '<meta property="og:title" content="Tyla - Jonas Jonaitis | Patogupirkti.lt">';

        yield 'heading wins over og:title' => [
            $ogTitle . '<H1 class="t">Tyla ir triukšmas</H1>', [
                'title' => 'Tyla ir triukšmas',
            ]];
        yield 'og:title without author and shop' => [
            $ogTitle, [
                'title' => 'Tyla',
            ]];
        yield 'og:title without an author' => [
            '<meta property="og:title" content="Tyla | Patogupirkti.lt">',
            [
                'title' => 'Tyla',
            ],
        ];
        yield 'heading entities and inner whitespace' => [
            "<h1>&quot;Tyla&quot;\n   d&#039;Arc</h1>",
            [
                'title' => '"Tyla" d\'Arc',
            ],
        ];
        yield 'microdata wins over the spec table' => [
            self::itemprops([
                'author' => 'Jonas Jonaitis',
                'description' => 'Pilnas aprašymas',
                'copyrightYear' => '2020',
                'numberOfPages' => '320',
                'isbn' => '978-609-01-0001-1',
            ])
            . '<meta property="og:description" content="Trumpas aprašymas">'
            . self::specs([
                'Autorius' => 'Petras Petraitis',
                'Išleidimo metai' => '2019',
                'Knygos puslapių skaičius' => '100',
                'ISBN ar kodas' => '9786094661587',
            ]),
            [
                'author' => 'Jonas Jonaitis',
                'description' => 'Pilnas aprašymas',
                'year' => 2020,
                'pages' => 320,
                'isbn' => '9786090100011',
            ],
        ];
        yield 'microdata alone' => [
            self::itemprops([
                'author' => 'Jonas Jonaitis',
                'isbn' => '9786090100011',
            ]),
            [
                'author' => 'Jonas Jonaitis',
                'isbn' => '9786090100011',
            ],
        ];
        yield 'invalid microdata isbn' => [
            self::itemprops([
                'isbn' => '9786090100012',
            ]), [
                'isbn' => null,
            ]];
        yield 'spec table alone' => [
            self::specs([
                'Autorius' => 'Petras Petraitis',
                'Išleidimo metai' => '2019',
                'ISBN ar kodas' => '978-609-01-0001-1',
            ]),
            [
                'author' => 'Petras Petraitis',
                'year' => 2019,
                'isbn' => '9786090100011',
            ],
        ];
        yield 'invalid spec isbn' => [
            self::specs([
                'ISBN ar kodas' => '9786090100012',
            ]), [
                'isbn' => null,
            ]];
        yield 'price with a decimal comma' => [
            self::itemprops([
                'price' => '1 299,50',
            ]), [
                'price' => '1299.50',
            ]];
        yield 'whole price' => [
            self::itemprops([
                'price' => '15',
            ]), [
                'price' => '15',
            ]];
        yield 'availability text wins over the schema link' => [
            '<span itemprop="availability" href="http://schema.org/InStock">InStock</span>',
            [
                'in_stock' => true,
            ],
        ];
        yield 'availability from the content attribute' => [
            '<meta itemprop="availability" content="InStock">',
            [
                'in_stock' => true,
            ],
        ];
        yield 'year range is no year' => [
            self::itemprops([
                'copyrightYear' => '2019-2020',
            ]), [
                'year' => null,
            ]];
        yield 'colon and space inside the label' => [
            self::specs([
                'Leidėjas :&nbsp;' => 'Alma littera',
            ]), [
                'publisher' => 'Alma littera',
            ]];
        yield 'publisher under its other label' => [
            self::specs([
                'Leidykla' => 'Baltos lankos',
            ]), [
                'publisher' => 'Baltos lankos',
            ]];
        yield 'empty repeated spec row' => [
            self::specs([
                'Leidėjas' => 'Alma littera',
            ]) . self::specs([
                'Leidėjas' => ' ',
            ]),
            [
                'publisher' => 'Alma littera',
            ],
        ];
        yield 'genre joins the breadcrumb' => [
            self::breadcrumb(['Pirmas', 'Romanai', 'Tyla']) . self::specs([
                'Žanras' => 'Detektyvai',
            ]),
            [
                'categories' => ['Romanai', 'Detektyvai'],
            ],
        ];
        yield 'genre already in the breadcrumb' => [
            self::breadcrumb(['Pirmas', 'Romanai', 'Tyla']) . self::specs([
                'Žanras' => 'Romanai',
            ]),
            [
                'categories' => ['Romanai'],
            ],
        ];
        yield 'single breadcrumb is a category' => [
            self::breadcrumb(['Romanai']), [
                'categories' => ['Romanai'],
            ]];
    }

    /**
     * @param list<string> $urls
     */
    private static function sitemap(string $root, string $entry, array $urls): string
    {
        $xml = "<{$root} xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">";
        foreach ($urls as $url) {
            $xml .= "<{$entry}><loc>\n  {$url}\n</loc></{$entry}>";
        }

        return $xml . "</{$root}>";
    }

    /**
     * @param array<string, mixed> $tracking
     */
    private function card(string $url, array $tracking, string $markup = ''): string
    {
        return '<div class="product"><a href="' . $url . '"></a>' . $markup
            . '<script>var product_tracking_data_7 = ' . json_encode($tracking, JSON_THROW_ON_ERROR) . ';</script></div>';
    }

    /**
     * @param array<string, string> $props
     */
    private static function itemprops(array $props): string
    {
        $html = '';
        foreach ($props as $prop => $value) {
            $html .= "<span itemprop=\"{$prop}\">{$value}</span>";
        }

        return $html;
    }

    /**
     * @param array<string, string> $specs
     */
    private static function specs(array $specs): string
    {
        $html = '';
        foreach ($specs as $label => $value) {
            $html .= "<tr><td class=\"title\">{$label}</td><td class=\"value\">{$value}</td></tr>";
        }

        return $html;
    }

    /**
     * @param list<string> $names
     */
    private static function breadcrumb(array $names): string
    {
        $html = '';
        foreach ($names as $name) {
            $html .= "<li itemprop=\"itemListElement\"><span itemprop=\"name\">{$name}</span></li>";
        }

        return $html;
    }

    /**
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $item
     */
    private function assertFields(array $expected, array $item): void
    {
        foreach ($expected as $field => $value) {
            self::assertArrayHasKey($field, $item);
            self::assertSame($value, $item[$field], $field);
        }
    }
}
