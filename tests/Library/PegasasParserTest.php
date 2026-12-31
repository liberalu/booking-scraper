<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Pegasas\Parser;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PegasasParserTest extends TestCase
{
    /**
     * @param array<string, mixed> $item
     */
    #[DataProvider('itemsWithoutAUrlKey')]
    public function testListedProductsNeedAUrlKey(array $item): void
    {
        $page = Parser::parseCategoryPage($this->graphqlBody([$item, [
            'url_key' => 'knyga-1',
        ]]))->toArray();

        self::assertSame(['https://www.pegasas.lt/knyga-1'], array_column($page['products'], 'url'));
    }

    /**
     * @return Iterator<string, array{array<string, mixed>}>
     */
    public static function itemsWithoutAUrlKey(): Iterator
    {
        yield 'missing' => [[
            'name' => 'Knyga',
        ]];
        yield 'empty' => [[
            'url_key' => '',
        ]];
        yield 'not text' => [[
            'url_key' => 7,
        ]];
    }

    /**
     * @param array<string, mixed> $item
     */
    #[DataProvider('graphqlFields')]
    public function testGraphqlField(array $item, string $field, mixed $expected): void
    {
        self::assertSame($expected, $this->graphqlProduct($item)[$field]);
    }

    /**
     * @return Iterator<string, array{array<string, mixed>, string, mixed}>
     */
    public static function graphqlFields(): Iterator
    {
        yield 'authors keep only named entries' => [
            [
                'author' => [
                    [
                        'author_label' => '',
                    ],
                    [
                        'author_label' => null,
                    ],
                    'junk',
                    [
                        'author_label' => 'Jonas Biliūnas',
                    ],
                    [
                        'author_label' => 'Žemaitė',
                    ],
                ],
            ],
            'author',
            'Jonas Biliūnas, Žemaitė',
        ];
        yield 'no authors' => [
            [
                'author' => [],
            ],
            'author',
            null,
        ];
        yield 'narrators keep only named entries' => [
            [
                'narrator' => ['', null, 5, 'Rima', 'Tomas'],
            ],
            'properties',
            [
                'narrator' => 'Rima, Tomas',
            ],
        ];
        yield 'no narrators' => [
            [
                'narrator' => [],
            ],
            'properties',
            null,
        ];
        yield 'categories are named once each' => [
            [
                'categories' => [
                    [
                        'name' => 'Poezija',
                    ],
                    [
                        'name' => '',
                    ],
                    [
                        'name' => null,
                    ],
                    'junk',
                    [
                        'name' => 'Poezija',
                    ],
                    [
                        'name' => 'Drama',
                    ],
                ],
            ],
            'categories',
            ['Poezija', 'Drama'],
        ];
        yield 'description skips what is not text' => [
            [
                'anotacija' => ['Pirma', 5, null, '<p>antra</p>'],
            ],
            'description',
            'Pirma antra',
        ];
        yield 'description entities are decoded' => [
            [
                'anotacija' => '&quot;A&quot; &amp; O&#039;B',
            ],
            'description',
            '"A" & O\'B',
        ];
        yield 'whole price given as an integer' => [self::priced(12, 12), 'price', '12'];
        yield 'whole price given as a decimal' => [self::priced(12.0, 12.0), 'price', '12.0'];
        yield 'odd whole price given as a decimal' => [self::priced(13.0, 13.0), 'price', '13.0'];
        yield 'price rounding down' => [self::priced(12.25, 12.25), 'price', '12.25'];
        yield 'price rounding up' => [self::priced(12.99, 12.99), 'price', '12.99'];
        yield 'price given as text' => [self::priced('9.90', '9.90'), 'price', '9.90'];
        yield 'price that is not a number' => [self::priced('nėra', 1), 'price', null];
        yield 'discounted' => [self::priced(8.5, 12), 'price_original', '12'];
        yield 'not discounted' => [self::priced(8.5, 8.5), 'price_original', null];
    }

    /**
     * @param list<array<string, mixed>> $categories
     */
    #[DataProvider('bookTypes')]
    public function testTypeAndFormat(array $categories, string $name, int $audio, string $type, ?string $format): void
    {
        $product = $this->graphqlProduct([
            'name' => $name,
            'is_audio_book' => $audio,
            'categories' => $categories,
        ]);

        self::assertSame($type, $product['type']);
        self::assertSame($format, $product['format']);
    }

    /**
     * @return Iterator<string, array{list<array<string, mixed>>, string, int, string, string|null}>
     */
    public static function bookTypes(): Iterator
    {
        $ebooks = [
            'id' => 6122,
            'name' => 'Elektroninės',
        ];
        $books = [
            'id' => 5051,
            'name' => 'Knygos',
        ];
        $toys = [
            'id' => 5157,
            'name' => 'Kitos prekės',
        ];

        yield 'e-book category first' => [[$ebooks, $books], 'X', 0, 'ebook', 'ebook'];
        yield 'e-book category last' => [[$books, $ebooks], 'X', 0, 'ebook', 'ebook'];
        yield 'printed' => [[$books], 'X', 0, 'book', 'book'];
        yield 'not a book' => [[$toys], 'X', 0, 'non_book', null];
        yield 'audiobook' => [[$books], 'X. Audioknyga', 1, 'audio', 'audiobook'];
        // U+212A KELVIN SIGN folds to a plain "k" only under Unicode rules.
        yield 'audiobook marker in another script form' => [[$books], "X. AUDIO\u{212A}NYGA", 1, 'audio', 'audiobook'];
    }

    /**
     * @param array<string, mixed> $labels
     */
    #[DataProvider('languages')]
    public function testOnlyLithuanianEditionsAreKept(array $labels, bool $kept): void
    {
        $page = Parser::parseProductPage($this->graphqlBody([$this->labelled($labels)]))->fields;

        self::assertSame(
            $kept ? 'graphql_sku_match' : 'graphql_non_lt_filtered',
            $this->firstReason($page)['key'],
        );
    }

    /**
     * @return Iterator<string, array{array<string, mixed>, bool}>
     */
    public static function languages(): Iterator
    {
        yield 'Lithuanian' => [[
            'Leidinio kalba' => 'Lietuvių',
        ], true];
        yield 'English' => [[
            'Leidinio kalba' => 'Anglų',
        ], false];
        yield 'not stated' => [[
            'Leidykla' => 'Baltos lankos',
        ], true];
    }

    /**
     * @param array<string, mixed> $labels
     */
    #[DataProvider('isbnLabels')]
    public function testIsbnAndEanLabels(array $labels, ?string $isbn, ?string $ean): void
    {
        $product = $this->graphqlProduct($this->labelled([
            ...$labels,
            'Spalvingumas' => 'Spalvota',
        ]));

        self::assertSame($isbn, $product['isbn']);
        self::assertSame(
            [
                'color' => 'Spalvota',
                ...($ean === null ? [] : [
                    'ean' => $ean,
                ]),
            ],
            $product['properties'],
        );
    }

    /**
     * @return Iterator<string, array{array<string, mixed>, string|null, string|null}>
     */
    public static function isbnLabels(): Iterator
    {
        yield 'neither' => [[], null, null];
        yield 'both the same' => [[
            'ISBN kodas' => '978-9955-08-248-4',
            'EAN kodas' => '9789955082484',
        ], '9789955082484', null];
        yield 'a valid ISBN beats another valid code' => [[
            'ISBN kodas' => '9789955082484',
            'EAN kodas' => '9780306406157',
        ], '9789955082484', '9780306406157'];
        yield 'ISBN only' => [[
            'ISBN kodas' => '9789955082484',
        ], '9789955082484', null];
        yield 'EAN only, and it is an ISBN' => [[
            'EAN kodas' => '9789955082484',
        ], '9789955082484', null];
        yield 'EAN only, and it is not an ISBN' => [[
            'EAN kodas' => '4010070612345',
        ], null, '4010070612345'];
        yield 'mistyped ISBN-10 from another publisher keeps its own number' => [[
            'ISBN kodas' => '9955082484',
            'EAN kodas' => '9780306406157',
        ], '9789955082484', '9780306406157'];
        yield 'mistyped ISBN-10 from the same publisher yields to the valid EAN' => [[
            'ISBN kodas' => '9955082400',
            'EAN kodas' => '9789955082484',
        ], '9789955082484', null];
        yield 'publisher prefix shared, title number not' => [[
            'ISBN kodas' => '9955082400',
            'EAN kodas' => '9789955089995',
        ], '9789955089995', null];
        yield 'neighbouring publisher prefix' => [[
            'ISBN kodas' => '9955082400',
            'EAN kodas' => '9789955092483',
        ], '9789955082408', '9789955092483'];
        yield 'mistyped ISBN-10 alone' => [[
            'ISBN kodas' => '9955082484',
        ], '9789955082484', null];
        yield 'mistyped ISBN-10 in the EAN field' => [[
            'EAN kodas' => '9955082480',
        ], '9789955082484', '9955082480'];
    }

    public function testAttributesMayArriveAsASingleContainer(): void
    {
        $product = $this->graphqlProduct([
            'product_page_attributes' => [
                'primary_attributes' => [
                    [
                        'label' => ['unusable'],
                        'value' => 'x',
                    ],
                    [
                        'label' => 'Leidykla',
                        'value' => 'Alma littera',
                    ],
                ],
                'secondary_attributes' => [
                    [
                        'label' => 'Vertėjas',
                        'value' => null,
                    ],
                ],
            ],
        ]);

        self::assertSame('Alma littera', $product['publisher']);
        self::assertNull($product['properties']);
    }

    /**
     * @param array<string, mixed> $labels
     */
    #[DataProvider('numericLabels')]
    public function testYearAndPageLabels(array $labels, ?int $year, ?int $pages): void
    {
        $product = $this->graphqlProduct($this->labelled($labels));

        self::assertSame($year, $product['year']);
        self::assertSame(
            $pages === null ? null : [
                'pages' => $pages,
            ],
            $product['properties'],
        );
    }

    /**
     * @return Iterator<string, array{array<string, mixed>, int|null, int|null}>
     */
    public static function numericLabels(): Iterator
    {
        foreach ([
            '1499' => null,
            '1500' => 1500,
            '2100' => 2100,
            '2101' => null,
            '2020-05-01' => 2020,
            'apie 2020' => null,
            '' => null,
        ] as $raw => $year) {
            yield "year \"{$raw}\"" => [[
                'Leidimo metai' => (string) $raw,
            ], $year, null];
        }
        foreach ([
            '320' => 320,
            ' 320 ' => 320,
            'apie 320' => null,
            '320-400' => null,
            '' => null,
        ] as $raw => $pages) {
            yield "pages \"{$raw}\"" => [[
                'Puslapių skaičius' => (string) $raw,
            ], null, $pages];
        }
    }

    /**
     * @param array<string, mixed> $labels
     * @param array{string|null, string|null, int|null, int|null} $expected
     */
    #[DataProvider('structuredData')]
    public function testStructuredDataFillsOnlyWhatTheLabelsLack(
        array $labels,
        mixed $structured,
        array $expected,
    ): void {
        $product = $this->graphqlProduct([
            ...$this->labelled($labels),
            'structured_data' => $structured,
        ]);
        $properties = is_array($product['properties']) ? $product['properties'] : [];

        self::assertSame(
            $expected,
            [$product['isbn'], $product['publisher'], $product['year'], $properties['pages'] ?? null],
        );
    }

    /**
     * @return Iterator<string, array{array<string, mixed>, mixed, array{string|null, string|null, int|null, int|null}}>
     */
    public static function structuredData(): Iterator
    {
        $labels = [
            'ISBN kodas' => '9789955082484',
            'Leidykla' => 'Etiketė',
            'Leidimo metai' => '2001',
            'Puslapių skaičius' => '100',
        ];
        $structured = json_encode([
            'mainEntity' => [
                'isbn' => '9780306406157',
                'publisher' => [
                    'name' => 'Struktūra',
                ],
                'datePublished' => 2002,
                'numberOfPages' => 200,
            ],
        ], JSON_THROW_ON_ERROR);

        yield 'labels complete' => [$labels, $structured, ['9789955082484', 'Etiketė', 2001, 100]];
        yield 'no labels' => [[], $structured, ['9780306406157', 'Struktūra', 2002, 200]];
        yield 'publisher as text' => [
            [],
            '{"mainEntity":{"publisher":"Vaga"}}',
            [null, 'Vaga', null, null],
        ];
        yield 'empty publisher' => [[], '{"mainEntity":{"publisher":""}}', [null, null, null, null]];
        yield 'decimal numbers' => [
            [],
            '{"mainEntity":{"numberOfPages":320.0,"datePublished":2020.0}}',
            [null, null, 2020, 320],
        ];
        yield 'flags are not numbers' => [
            [],
            '{"mainEntity":{"numberOfPages":true,"datePublished":true}}',
            [null, null, null, null],
        ];
        yield 'no main entity' => [[], '{"name":"X"}', [null, null, null, null]];
        yield 'main entity is not an object' => [[], '{"mainEntity":"X"}', [null, null, null, null]];
        yield 'not JSON' => [[], '<script>', [null, null, null, null]];
        yield 'not text' => [$labels, null, ['9789955082484', 'Etiketė', 2001, 100]];
        foreach ([
            'ISBN kodas' => ['9780306406157', 'Etiketė', 2001, 100],
            'Leidykla' => ['9789955082484', 'Struktūra', 2001, 100],
            'Leidimo metai' => ['9789955082484', 'Etiketė', 2002, 100],
            'Puslapių skaičius' => ['9789955082484', 'Etiketė', 2001, 200],
        ] as $missing => $expected) {
            $rest = array_diff_key($labels, [
                $missing => true,
            ]);
            yield "only {$missing} missing" => [$rest, $structured, $expected];
        }
    }

    /**
     * @param array<string, mixed> $item
     */
    #[DataProvider('lupasearchFields')]
    public function testLupasearchField(array $item, string $field, mixed $expected): void
    {
        $products = Parser::parseLupasearchResponse($this->lupasearchBody($item))->toArray()['products'];

        self::assertCount(1, $products);
        self::assertSame($expected, $products[0][$field]);
    }

    /**
     * @return Iterator<string, array{array<string, mixed>, string, mixed}>
     */
    public static function lupasearchFields(): Iterator
    {
        yield 'authors keep only named entries' => [
            [
                'autorius' => ['', null, 'Jonas Biliūnas', 'Žemaitė'],
            ],
            'author',
            'Jonas Biliūnas, Žemaitė',
        ];
        yield 'no authors' => [
            [
                'autorius' => [],
            ],
            'author',
            null,
        ];
        yield 'unusable category ids are ignored' => [
            [
                'category_ids' => ['x', null, 5051],
            ],
            'categories',
            ['Knygos'],
        ];
        yield 'discounted' => [
            [
                'price' => 8.5,
                'regular_price' => 12,
            ],
            'price_original',
            '12',
        ];
        yield 'same price in another notation' => [
            [
                'price' => '12.00',
                'regular_price' => 12,
            ],
            'price_original',
            null,
        ];
        yield 'regular price alone is not a discount' => [
            [
                'regular_price' => 12,
            ],
            'price_original',
            null,
        ];
        yield 'price alone is not a discount' => [
            [
                'price' => 12,
            ],
            'price_original',
            null,
        ];
        yield 'regular price that is not a number' => [
            [
                'price' => 12,
                'regular_price' => 'nėra',
            ],
            'price_original',
            null,
        ];
        yield 'whole discount rate' => [
            [
                'discount_rate' => 10,
            ],
            'properties',
            [
                'discount_rate' => 10.0,
            ],
        ];
        yield 'cover type' => [
            [
                'virselio_tipas' => ['Kietas'],
            ],
            'properties',
            [
                'cover_type' => 'Kietas',
            ],
        ];
        yield 'blank cover type' => [
            [
                'virselio_tipas' => [' '],
            ],
            'properties',
            null,
        ];
        foreach ([
            'one' => [1, true],
            'true' => [true, true],
            'zero' => [0, false],
            'false' => [false, false],
            'null' => [null, false],
        ] as $name => [$raw, $expected]) {
            yield "in stock: {$name}" => [[
                'in_stock' => $raw,
            ], 'in_stock', $expected];
        }
    }

    /**
     * @param list<mixed> $categoryIds
     */
    #[DataProvider('englishCategoryIds')]
    public function testLupasearchSkipsTheEnglishCategory(array $categoryIds): void
    {
        $listed = Parser::parseLupasearchResponse($this->lupasearchBody([
            'category_ids' => $categoryIds,
        ]))->toArray();

        self::assertSame([], $listed['products']);
    }

    /**
     * @return Iterator<string, array{list<mixed>}>
     */
    public static function englishCategoryIds(): Iterator
    {
        yield 'number' => [[5051, 8128]];
        yield 'text' => [['8128']];
    }

    #[DataProvider('lupasearchTotals')]
    public function testLupasearchTotal(string $body, int $expected): void
    {
        self::assertSame($expected, Parser::parseLupasearchResponse($body)->toArray()['total']);
    }

    /**
     * @return Iterator<string, array{string, int}>
     */
    public static function lupasearchTotals(): Iterator
    {
        yield 'missing' => ['{"items":[]}', 0];
        yield 'number' => ['{"total":42}', 42];
        yield 'text' => ['{"total":"42"}', 42];
        yield 'text before the number' => ['{"total":"apie 42"}', 0];
        yield 'two numbers' => ['{"total":"4 42"}', 0];
        yield 'text after the number' => ['{"total":"42+"}', 0];
    }

    #[DataProvider('scanUrls')]
    public function testRewriteScanUrlKeepsSchemeAndSku(string $url, string $base, string $sku): void
    {
        $rewritten = Parser::rewriteScanUrl($url);

        self::assertNotNull($rewritten);
        self::assertStringStartsWith($base . '/graphql?query=', $rewritten['url']);
        self::assertStringContainsString(rawurlencode("{sku:{eq:\"{$sku}\"}}"), $rewritten['url']);
    }

    /**
     * @return Iterator<string, array{string, string, string}>
     */
    public static function scanUrls(): Iterator
    {
        yield 'plain http' => ['http://localhost/knyga-123', 'http://localhost', '000000000000000123'];
        yield 'repeated trailing slash' => [
            'https://www.pegasas.lt/knyga-123//',
            'https://www.pegasas.lt',
            '000000000000000123',
        ];
    }

    public function testADashIsNoPublisherAndABlankDescriptionIsNone(): void
    {
        $product = $this->graphqlProduct([
            'structured_data' => '{"mainEntity":{"publisher":" - "}}',
            'anotacija' => '<p>&nbsp;</p>',
        ]);

        self::assertSame([null, null], [$product['publisher'], $product['description']]);
    }

    public function testBookFlagDecidesWithoutCategoryEvidence(): void
    {
        self::assertSame('book', Parser::deriveBookType(true, false));
        self::assertSame('non_book', Parser::deriveBookType(false, false));
    }

    public function testBookCategoryIsRecognisedInCapitals(): void
    {
        self::assertTrue(Parser::categoriesIndicateBook(['GROŽINĖ']));
    }

    #[DataProvider('isbns')]
    public function testCoerceIsbn(mixed $raw, ?string $expected): void
    {
        self::assertSame($expected, Parser::coerceIsbn($raw));
    }

    /**
     * @return Iterator<string, array{mixed, string|null}>
     */
    public static function isbns(): Iterator
    {
        yield 'surrounding whitespace' => ["\t9789955082484\n", '9789955082484'];
        yield 'hyphenated ISBN-10 with a wrong check digit' => ['9955-08-248-0', '9789955082484'];
        yield 'spaced ISBN-10 with a wrong check digit' => ['9955 08 248 0', '9789955082484'];
        yield 'ISBN-13 with a wrong check digit' => ['9789955082480', null];
        yield 'ten characters that are not an ISBN' => ['99550B2484', null];
        yield 'number' => [9789955082484, null];
    }

    public function testAPageWithoutDataScoresZero(): void
    {
        $page = Parser::parseProductPage('')->fields;

        self::assertSame(0, $page['book_score']);
        self::assertSame([
            'key' => 'pwa_shell_no_data',
            'points' => 0,
        ], $this->firstReason($page));
    }

    #[DataProvider('answersWithoutAProduct')]
    public function testOnlyAnEmptyAnswerWithoutErrorsMeansThereIsNoSuchProduct(string $body, string $reason): void
    {
        self::assertSame($reason, $this->firstReason(Parser::parseProductPage($body)->fields)['key']);
    }

    /**
     * @return Iterator<string, array{string, string}>
     */
    public static function answersWithoutAProduct(): Iterator
    {
        yield 'nothing found' => ['{"data":{"products":{"items":[]}}}', Parser::REASON_NO_SUCH_PRODUCT];
        yield 'nothing found, with errors' => ['{"data":{"products":{"items":[]}},"errors":[{}]}', Parser::REASON_API_ERROR];
        yield 'no answer' => ['{"data":{}}', Parser::REASON_API_ERROR];
    }

    /**
     * @return array<string, mixed>
     */
    private static function priced(mixed $final, mixed $regular): array
    {
        return [
            'price_range' => [
                'minimum_price' => [
                    'final_price' => [
                        'value' => $final,
                    ],
                    'regular_price' => [
                        'value' => $regular,
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $labels
     * @return array<string, mixed>
     */
    private function labelled(array $labels): array
    {
        $attributes = [];
        foreach ($labels as $label => $value) {
            $attributes[] = [
                'label' => $label,
                'value' => $value,
            ];
        }

        return [
            'url_key' => 'knyga-1',
            'product_page_attributes' => [[
                'primary_attributes' => $attributes,
            ]],
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function graphqlProduct(array $item): array
    {
        $products = Parser::parseCategoryPage($this->graphqlBody([[
            'url_key' => 'knyga-1',
            ...$item,
        ]]))->toArray()['products'];

        self::assertCount(1, $products);

        return $products[0];
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function graphqlBody(array $items): string
    {
        return json_encode([
            'data' => [
                'products' => [
                    'items' => $items,
                ],
            ],
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param array<string, mixed> $item
     */
    private function lupasearchBody(array $item): string
    {
        return json_encode([
            'items' => [$item],
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param array<string, mixed> $page
     * @return array<mixed>
     */
    private function firstReason(array $page): array
    {
        $reasons = $page['book_score_reasons'];
        self::assertIsArray($reasons);
        $first = $reasons[0] ?? null;
        self::assertIsArray($first);

        return $first;
    }
}
