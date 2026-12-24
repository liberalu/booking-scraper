<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Almalittera\Parser;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AlmalitteraParserTest extends TestCase
{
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
            Parser::parseProductPage('<html><body></body></html>'),
        );
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('structuredData')]
    public function testReadsStructuredData(string $html, array $expected): void
    {
        $this->assertFields($expected, Parser::parseProductPage($html));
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
        $this->assertFields($expected, Parser::parseProductPage(self::specs($specs)));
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
        ], JSON_THROW_ON_ERROR))['products'];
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
