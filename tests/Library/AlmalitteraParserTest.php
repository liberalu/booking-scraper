<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Almalittera\Parser;
use App\Support\BookClassifier;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Typed;

final class AlmalitteraParserTest extends TestCase
{
    private const string BOOK_SKU = '000000000001115408';

    /**
     * @param array<string, mixed> $product
     * @param array<string, mixed> $expected
     */
    #[DataProvider('listingProducts')]
    public function testReadsAListingProduct(array $product, array $expected): void
    {
        $products = $this->listing([[
            'handle' => 'knyga',
            ...$product,
        ]]);

        self::assertCount(1, $products);
        $this->assertFields($expected, $products[0]);
    }

    public static function listingProducts(): Iterator
    {
        yield 'bare product' => [
            [],
            [
                'url' => 'https://almalittera.lt/products/knyga',
                'title' => null,
                'author' => null,
                'price' => null,
                'in_stock' => false,
                'sku' => null,
                'image_url' => null,
                'type' => 'book',
                'properties' => null,
            ],
        ];
        yield 'variant without availability' => [[
            'variants' => [[
                'price' => '9.99',
            ]],
        ], [
            'price' => '9.99',
            'in_stock' => false,
        ]];
        yield 'availability as a number' => [[
            'variants' => [[
                'available' => 1,
            ]],
        ], [
            'in_stock' => true,
        ]];
        yield 'integer price' => [[
            'variants' => [[
                'price' => 12,
            ]],
        ], [
            'price' => '12',
        ]];
        yield 'decimal price' => [[
            'variants' => [[
                'price' => 12.5,
            ]],
        ], [
            'price' => '12.5',
        ]];
        yield 'sold out variant' => [[
            'variants' => [[
                'available' => false,
            ]],
        ], [
            'in_stock' => false,
        ]];
        yield 'any available variant' => [[
            'variants' => [[
                'price' => '9.99',
                'sku' => 'AL-1',
                'available' => false,
            ], 'junk', [
                'price' => '7.99',
                'sku' => 'AL-2',
                'available' => true,
            ]],
        ], [
            'price' => '9.99',
            'sku' => 'AL-1',
            'in_stock' => true,
        ]];
        yield 'blank sku' => [[
            'variants' => [[
                'sku' => ' ',
            ]],
        ], [
            'sku' => null,
        ]];
        yield 'padded sku' => [[
            'variants' => [[
                'sku' => ' AL-1 ',
            ]],
        ], [
            'sku' => 'AL-1',
        ]];
        yield 'title entities' => [[
            'title' => '&quot;Tyla&quot; &amp; d&#039;Arc',
        ], [
            'title' => '"Tyla" & d\'Arc',
        ]];
        yield 'image' => [[
            'images' => [[
                'src' => 'https://cdn/a.jpg',
            ]],
        ], [
            'image_url' => 'https://cdn/a.jpg',
        ]];
        yield 'image without a usable source' => [[
            'images' => [[
                'src' => false,
            ]],
        ], [
            'image_url' => null,
        ]];
        yield 'images of the wrong type' => [[
            'images' => 'a.jpg',
        ], [
            'image_url' => null,
        ]];
        yield 'padded product type' => [[
            'product_type' => ' EPUB ',
        ], [
            'type' => 'ebook',
        ]];
        yield 'lower-case tag' => [[
            'tags' => ['epub'],
        ], [
            'type' => 'ebook',
            'properties' => [
                'shopify_tags' => ['epub'],
            ],
        ]];
        yield 'tag string' => [[
            'tags' => 'Romanai, ,Naujienos',
        ], [
            'properties' => [
                'shopify_tags' => ['Romanai', 'Naujienos'],
            ],
        ]];
        yield 'tag list with junk' => [[
            'tags' => [5, '', 'Romanai', null],
        ], [
            'properties' => [
                'shopify_tags' => ['Romanai'],
            ],
        ]];
    }

    #[DataProvider('goods')]
    public function testGoodsAreNotBooks(string $title, string $sku): void
    {
        [$listed] = $this->listing([[
            'handle' => 'preke',
            'title' => $title,
            'variants' => [[
                'price' => '9.99',
                'sku' => $sku,
            ]],
        ]]);
        self::assertSame('non_book', $listed['type']);
        self::assertTrue(BookClassifier::rejectsListing($listed));

        $page = Parser::parseProductPage($this->page($title, $sku))->fields;
        self::assertSame('non_book', $page['type']);
        self::assertFalse($page['is_book_product']);
        self::assertSame(7, $page['book_score']);
        self::assertContains([
            'key' => 'blocked_goods',
            'points' => 0,
        ], Typed::array($page['book_score_reasons'] ?? null));
    }

    public static function goods(): Iterator
    {
        yield 'record' => ['Queen: Flash Gordon (180g)', '000000000005203143'];
        yield 'record without padding' => ['Daft Punk Homework', '5203143'];
        yield 'gift voucher' => ['Dovanų kuponas', '000000000021001390'];
        yield 'packing fee' => ['Pakavimo mokestis', '000000000021001412'];
        yield 'exercise book' => ['Sąsiuvinis MINDAUGAS KARALIUS, 12 l., linijomis', self::BOOK_SKU];
        yield 'branded exercise book' => ['Holly Webb sąsiuvinis BRITA, 24 l., langeliais', self::BOOK_SKU];
        yield 'music book' => ['Natų sąsiuvinis MUZIKA, A5, 12 l. (2022)', self::BOOK_SKU];
        yield 'notebook' => ['Iš širdies į širdį. Mano žvilganti užrašinė', self::BOOK_SKU];
        yield 'bookmark' => ['Knygos skirtukas „Drakonų diena“', self::BOOK_SKU];
        yield 'card deck' => ['Apie pinigus su vaikais. Diskusijų kortelės', self::BOOK_SKU];
        yield 'free gift' => ['DOVANA „Makalius“ kojinės', self::BOOK_SKU];
        yield 'reading log' => ['Skaitinių dienoraštis. Perskaityk knygą ir aprašyk', self::BOOK_SKU];
        yield 'calendar' => ['Mikė Pūkuotukas. Gerų minčių kalendorius 2027 ', '000000000022865288'];
        yield 'poster' => ['Kakė Makė. Abėcėlė. Dvipusis spalvinimo plakatas', self::BOOK_SKU];
    }

    #[DataProvider('booksNamedLikeGoods')]
    public function testBooksNamedLikeGoodsStayBooks(string $title, string $sku): void
    {
        [$listed] = $this->listing([[
            'handle' => 'knyga',
            'title' => $title,
            'variants' => [[
                'sku' => $sku,
            ]],
        ]]);
        self::assertSame('book', $listed['type']);

        $page = Parser::parseProductPage($this->page($title, $sku))->fields;
        self::assertSame('book', $page['type']);
        self::assertTrue($page['is_book_product']);
        self::assertNotContains('blocked_goods', array_column(Typed::array($page['book_score_reasons'] ?? null), 'key'));
    }

    public static function booksNamedLikeGoods(): Iterator
    {
        yield 'novel about an exercise book' => ['Storas sąsiuvinis', self::BOOK_SKU];
        yield 'novel about a notebook' => ['Dainos iš mėlynos užrašinės', self::BOOK_SKU];
        yield 'title with a gift' => ['Dovana. 12 gyvenimo pamokų', self::BOOK_SKU];
        yield 'activity calendar' => ['Kakės Makės veiklos kalendorius', self::BOOK_SKU];
        yield 'atlas with a poster' => ['Pirmasis atlasas. Su pasaulio žemėlapio plakatu', self::BOOK_SKU];
        yield 'licensed title' => ['Zuikiai. Nuotykiai pievelėje', '000000000002193031'];
        yield 'e-book range is not the voucher range' => ['Žemė', '000000000011001390'];
        yield 'digits around a goods number' => ['Žemė', '000000000015203143'];
        yield 'digits after a goods number' => ['Žemė', '000000000052031431'];
    }

    public function testARecordIsKnownByItsTag(): void
    {
        self::assertSame('non_book', Parser::bookTypeFromShopify('', ['Naujienos', 'nop', 'vinilai']));
    }

    public function testSkipsProductsWithoutAHandle(): void
    {
        $products = $this->listing([
            [
                'title' => 'Be nuorodos',
            ],
            [
                'handle' => '',
            ],
            [
                'handle' => 7,
            ],
            [
                'handle' => 'knyga',
            ],
        ]);

        self::assertSame(['https://almalittera.lt/products/knyga'], array_column($products, 'url'));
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
    #[DataProvider('structuredData')]
    public function testReadsStructuredData(string $html, array $expected): void
    {
        $this->assertFields($expected, Parser::parseProductPage($html)->fields);
    }

    #[DataProvider('ebookTitles')]
    public function testAnEbookIsKnownByItsTitle(string $title, string $type): void
    {
        $this->assertFields([
            'type' => $type,
        ], Parser::parseProductPage($this->page($title, '000000000011002013'))->fields);
    }

    public static function ebookTitles(): Iterator
    {
        yield 'no space' => ['Radybos. E.knyga', 'ebook'];
        yield 'space' => ['Radybos. E. knyga', 'ebook'];
        yield 'word ending in an accented letter and e' => ['Pasaka apiųe. knyga vaikams', 'book'];
        yield 'word ending in e' => ['Pasaka apie. Knyga vaikams', 'book'];
    }

    public static function structuredData(): Iterator
    {
        $full = [
            '@type' => 'Product',
            'name' => 'Pirma',
            'description' => 'Pirmas aprašymas',
            'brand' => [
                'name' => 'Jonas Jonaitis',
            ],
            'image' => 'https://cdn/1.jpg',
            'gtin13' => '9786090100011',
            'isbn' => '9786090100028',
            'offers' => [
                'price' => '10.00',
                'availability' => 'https://schema.org/InStock',
                'sku' => 'S1',
            ],
        ];
        $expected = [
            'title' => 'Pirma',
            'description' => 'Pirmas aprašymas',
            'author' => 'Jonas Jonaitis',
            'image_url' => 'https://cdn/1.jpg',
            'isbn' => '9786090100011',
            'price' => '10.00',
            'in_stock' => true,
            'sku' => 'S1',
        ];

        yield 'first product wins over a later one' => [
            self::ld($full, [
                '@type' => 'Product',
                'name' => 'Antra',
                'description' => 'Antras aprašymas',
                'brand' => [
                    'name' => 'Petras Petraitis',
                ],
                'image' => 'https://cdn/2.jpg',
                'gtin13' => '9786090100035',
                'offers' => [
                    'price' => '20.00',
                    'availability' => 'https://schema.org/OutOfStock',
                    'sku' => 'S2',
                ],
            ]),
            [
                ...$expected,
                'schema_types' => ['Product'],
            ],
        ];
        yield 'later product without an offer sku' => [
            self::ld($full, [
                '@type' => 'Product',
                'offers' => [
                    'price' => '20.00',
                ],
            ]),
            $expected,
        ];
        yield 'structured data wins over the spec table' => [
            self::ld($full) . self::specs([
                'ISBN kodas' => '9786090100042',
                'EAN kodas' => '9786090100059',
                'SKU' => 'S3',
            ]),
            $expected,
        ];
        yield 'other schemas are skipped' => [
            self::ld([
                '@type' => 'Organization',
                'name' => 'Alma littera',
            ], $full),
            [
                ...$expected,
                'schema_types' => ['Organization', 'Product'],
            ],
        ];
        yield 'block that is not an object' => [
            '<script type="application/ld+json">null</script>' . self::ld($full),
            $expected,
        ];
        yield 'book schema' => [
            self::ld([
                '@type' => 'Book',
                'name' => 'Knyga',
            ]), [
                'title' => 'Knyga',
                'schema_types' => ['Book'],
            ]];
        yield 'several types' => [
            self::ld([
                '@type' => ['Product', 'Book'],
                'name' => 'Knyga',
            ]),
            [
                'title' => 'Knyga',
                'schema_types' => ['Book', 'Product'],
            ],
        ];
        yield 'isbn without gtin13' => [
            self::ld([
                '@type' => 'Book',
                'isbn' => '9786090100028',
            ]), [
                'isbn' => '9786090100028',
            ]];
        yield 'types of the wrong kind' => [
            self::ld([
                '@type' => ['Product', 5],
            ]), [
                'schema_types' => ['Product'],
            ]];
        yield 'first of several images' => [
            self::ld([
                '@type' => 'Product',
                'image' => ['https://cdn/1.jpg', 'https://cdn/2.jpg'],
            ]),
            [
                'image_url' => 'https://cdn/1.jpg',
            ],
        ];
        yield 'single image in a list' => [
            self::ld([
                '@type' => 'Product',
                'image' => ['https://cdn/1.jpg'],
            ]), [
                'image_url' => 'https://cdn/1.jpg',
            ]];
        yield 'image of the wrong type' => [
            self::ld([
                '@type' => 'Product',
                'image' => [false],
            ]), [
                'image_url' => null,
            ]];
        yield 'list of entities' => [
            '<script type="application/ld+json">["junk",{"@type":"BreadcrumbList"},{"@type":"Product","name":"Knyga"}]</script>',
            [
                'title' => 'Knyga',
                'schema_types' => ['BreadcrumbList', 'Product'],
            ],
        ];
        yield 'unreadable availability' => [
            self::ld([
                '@type' => 'Product',
                'offers' => [
                    'availability' => 5,
                ],
            ]),
            [
                'in_stock' => null,
            ],
        ];
        yield 'any available offer' => [
            self::ld([
                '@type' => 'Product',
                'offers' => ['junk', [
                    'price' => '5.00',
                    'availability' => 'https://schema.org/OutOfStock',
                    'sku' => ' S1 ',
                ], [
                    'price' => '4.00',
                    'availability' => 'https://schema.org/InStock',
                    'sku' => 'S2',
                ]],
            ]),
            [
                'price' => '5.00',
                'sku' => 'S1',
                'in_stock' => true,
            ],
        ];
        yield 'one invalid byte costs one character' => [
            "<p>\xC2</p>" . self::ld([
                '@type' => 'Product',
                'name' => 'Knyga',
            ]) . self::specs([
                'ISBN kodas' => "978\xC2",
            ]),
            [
                'title' => 'Knyga',
                'isbn' => '978?',
            ],
        ];
        yield 'offer without availability' => [
            self::ld([
                '@type' => 'Product',
                'offers' => [
                    'price' => '10.00',
                ],
            ]),
            [
                'price' => '10.00',
                'in_stock' => null,
                'sku' => null,
            ],
        ];
        yield 'empty offer sku falls back to the spec table' => [
            self::ld([
                '@type' => 'Product',
                'offers' => [
                    'price' => '10.00',
                    'sku' => '',
                ],
            ]) . self::specs([
                'SKU' => 'S3',
            ]),
            [
                'sku' => 'S3',
            ],
        ];
        yield 'e-book marker with a compatibility K' => [
            self::ld([
                '@type' => 'Product',
                'name' => "Tyla (E.\u{212A}NYGA)",
            ]),
            [
                'format' => 'ebook',
            ],
        ];
    }

    /**
     * @param array<string, string> $specs
     * @param array<string, mixed>  $expected
     */
    #[DataProvider('specTables')]
    public function testReadsTheSpecTable(array $specs, array $expected): void
    {
        $this->assertFields($expected, Parser::parseProductPage(self::specs($specs))->fields);
    }

    public static function specTables(): Iterator
    {
        yield 'non-breaking spaces around a label' => [[
            "\u{00A0}SKU\u{00A0}" => 'S1',
        ], [
            'sku' => 'S1',
        ]];
        yield 'isbn row wins over the ean row' => [
            [
                'ISBN kodas' => '9786090100042',
                'EAN kodas' => '9786090100059',
            ],
            [
                'isbn' => '9786090100042',
            ],
        ];
        yield 'space before the colon' => [[
            'ISBN kodas :' => '9786090100042',
        ], [
            'isbn' => '9786090100042',
        ]];
        yield 'stray NUL after the colon' => [[
            "ISBN kodas:\0" => '9786090100042',
        ], [
            'isbn' => '9786090100042',
        ]];
        yield 'padded value' => [[
            'Viršelio tipas:' => "Kietas \n",
        ], [
            'cover_type' => 'Kietas',
            'format' => 'hardcover',
        ]];
        yield 'value entities' => [[
            'Vertėjas:' => 'Ona &quot;Onutė&quot; O&#039;Hara',
        ], [
            'translator' => 'Ona "Onutė" O\'Hara',
        ]];
        yield 'page count' => [[
            'Puslapių skaičius:' => '320',
        ], [
            'pages' => 320,
            'format' => 'book',
        ]];
        yield 'page range is no page count' => [[
            'Puslapių skaičius:' => '120-130',
        ], [
            'pages' => null,
        ]];
        yield 'year with a suffix' => [[
            'Leidimo metai:' => '2019 m.',
        ], [
            'year' => 2019,
        ]];
        yield 'label without a leading year' => [[
            'Leidimo metai:' => 'Nr. 12345',
        ], [
            'year' => null,
        ]];
    }

    /**
     * @param  list<array<string, mixed>> $products
     * @return list<array<string, mixed>>
     */
    private function listing(array $products): array
    {
        return Parser::parseCategoryPage(json_encode([
            'products' => $products,
        ], JSON_THROW_ON_ERROR))->toArray()['products'];
    }

    /**
     * A page the shared classifier alone takes for a book.
     */
    private function page(string $title, string $sku): string
    {
        return self::ld([
            '@type' => 'Product',
            'name' => $title,
            'brand' => [
                'name' => 'Jonas Jonaitis',
            ],
            'gtin13' => '9786090171363',
            'offers' => [
                'sku' => $sku,
            ],
        ]) . self::specs([
            'Leidimo metai' => '2021 10 22',
        ]);
    }

    /**
     * @param array<string, mixed> $blocks
     */
    private static function ld(array ...$blocks): string
    {
        $html = '';
        foreach ($blocks as $block) {
            $html .= '<script type="application/ld+json">' . json_encode($block, JSON_THROW_ON_ERROR) . '</script>';
        }

        return $html;
    }

    /**
     * @param array<string, string> $specs
     */
    private static function specs(array $specs): string
    {
        $rows = '';
        foreach ($specs as $label => $value) {
            $rows .= "<p><span class=\"product-full-width__description-specs-name\">{$label}</span> {$value}</p>";
        }

        return "<div class=\"product-full-width__description-specs\">{$rows}</div>";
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
