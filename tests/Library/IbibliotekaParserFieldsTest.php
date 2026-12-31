<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Ibiblioteka\Parser;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IbibliotekaParserFieldsTest extends TestCase
{
    #[DataProvider('details')]
    public function testDetailField(mixed $record, string $field, mixed $expected): void
    {
        self::assertSame($expected, $this->detail($record)[$field]);
    }

    /**
     * @return Iterator<string, array{mixed, string, mixed}>
     */
    public static function details(): Iterator
    {
        yield 'duration before a trailing separator' => [
            [
                'publicationFormat' => 'SOUND',
                'allPhysicalAttributes' => '1 diskas (5 val., 12 min., )',
            ],
            'duration',
            '5 val., 12 min.',
        ];
        yield 'pages abbreviated as psl.' => [
            [
                'allPhysicalAttributes' => '320 psl.',
            ],
            'pages',
            320,
        ];
        yield 'code preferred to the language name' => [
            [
                'languages' => [[
                    'code' => 'lit',
                    'nameLt' => 'lietuvių',
                ]],
            ],
            'language',
            'lit',
        ];
        yield 'publisher preferred to the producer' => [
            [
                'publisher' => 'Briedis',
                'unimarcContentHtml' => [
                    'htmlLines' => [[
                        'htmlFragments' => array_map(static fn (array $fragment): array => [
                            'style' => "unimarc-{$fragment[0]}",
                            'text' => $fragment[1],
                        ], [
                            ['field', '210'],
                            ['indicator', ' '],
                            ['indicator', ' '],
                            ['subfield', '$g'],
                            ['text', 'Petro ofsetas'],
                            ['subfield', '$h'],
                            ['text', '2022'],
                        ]),
                    ]],
                ],
            ],
            'publisher',
            'Briedis',
        ];
        yield 'numeric code' => [[
            'code' => 814700,
        ], 'libis_code', '814700'];
        yield 'fractional code' => [[
            'code' => 1.5,
        ], 'libis_code', '1.5'];
        yield 'boolean code' => [[
            'code' => true,
        ], 'libis_code', null];
        yield 'whole rating' => [[
            'rateAverage' => 4,
        ], 'libis_rating', 4.0];
        yield 'fractional rating' => [[
            'rateAverage' => 4.5,
        ], 'libis_rating', 4.5];
        yield 'rating as text' => [[
            'rateAverage' => '4.5',
        ], 'libis_rating', 4.5];
        yield 'rating that is not a number' => [[
            'rateAverage' => '4.5 iš 5',
        ], 'libis_rating', null];
        yield 'rating of another type' => [[
            'rateAverage' => true,
        ], 'libis_rating', null];
        yield 'review count' => [[
            'rateNumber' => 12,
        ], 'libis_review_count', 12];
        yield 'review count as text' => [[
            'rateNumber' => '12',
        ], 'libis_review_count', 12];
        yield 'review count inside a sentence' => [[
            'rateNumber' => '5 iš 12',
        ], 'libis_review_count', null];
        yield 'review count with a suffix' => [[
            'rateNumber' => '12+',
        ], 'libis_review_count', null];
        yield 'review count of another type' => [[
            'rateNumber' => true,
        ], 'libis_review_count', null];
        yield 'upcoming as true' => [[
            'upcomingRelease' => true,
        ], 'upcoming_release', true];
        yield 'upcoming as one' => [[
            'upcomingRelease' => 1,
        ], 'upcoming_release', true];
        yield 'upcoming as zero' => [[
            'upcomingRelease' => 0,
        ], 'upcoming_release', false];
        yield 'isbn list' => [
            [
                'isbn' => ['', 9786094802966, '978-609-480-296-6', '9986-02-123-4', '123'],
            ],
            'isbns',
            [
                [
                    'isbn' => '978-609-480-296-6',
                    'type' => 'isbn13',
                ],
                [
                    'isbn' => '9986-02-123-4',
                    'type' => 'isbn10',
                ],
                [
                    'isbn' => '123',
                    'type' => 'unknown',
                ],
            ],
        ];
        yield 'volumes under the id the search uses' => [
            [
                'multipart' => true,
                'parts' => [[
                    'id' => '104057',
                    'code' => 'C1B0000033152',
                ]],
            ],
            '_part_urls',
            ['https://ibiblioteka.lt/metis-api/bibliographic-records/public/104057'],
        ];
        yield 'untitled volume' => [[
            'source' => 'Narbutas, Teodoras. Istorija, T. 5',
        ], 'title', 'Narbutas, Teodoras. Istorija, T. 5'];
        yield 'citation of an untitled volume' => [[
            'source' => 'Narbutas, Teodoras. Istorija, T. 5',
        ], 'volume_citation', 'Narbutas, Teodoras. Istorija, T. 5'];
        yield 'titled volume' => [[
            'title' => 'Vytauto valdymas',
            'source' => 'Narbutas, Teodoras. Istorija, T. 6',
        ], 'volume_citation', null];
        yield 'the work a volume belongs to' => [[
            'sourceId' => 'C1B0000033151',
        ], 'parent_libis_code', 'C1B0000033151'];
        yield 'volumes without a code' => [
            [
                'multipart' => true,
                'parts' => [[
                    'code' => '',
                ], [], 'x', [
                    'code' => 'C2',
                ]],
            ],
            '_part_urls',
            ['https://ibiblioteka.lt/metis-api/bibliographic-records/public/C2'],
        ];
    }

    public function testAuthorsAreNumberedOnceEach(): void
    {
        $authors = $this->detail([
            'authorViews' => [
                [
                    'titleLt' => 'Pirmas',
                    'value' => 'First',
                    'code' => 'A1',
                ],
                [
                    'titleLt' => 'Pirmas',
                    'code' => 'A1',
                ],
                [
                    'value' => 'Antras',
                ],
                [
                    'value' => 'Trečias',
                    'code' => 'A3',
                ],
            ],
        ])['authors'];

        self::assertSame([
            $this->contributor('Pirmas', 'A1', 'author', 0),
            $this->contributor('Antras', null, 'author', 1),
            $this->contributor('Trečias', 'A3', 'author', 2),
        ], $authors);
    }

    public function testEveryKnownRoleOfAPersonIsKept(): void
    {
        $authors = $this->detail([
            'persons' => [
                [
                    'titleLt' => 'Onaitė, Ona',
                    'name' => 'Ona',
                    'code' => 'P1',
                    'types' => [[
                        'code' => '999',
                    ], [
                        'code' => '070',
                    ], [
                        'code' => '080',
                    ], [
                        'code' => '730',
                    ]],
                ],
                [
                    'name' => 'Jonaitis, Jonas',
                    'code' => 'P2',
                    'types' => [[
                        'code' => '730',
                    ]],
                ],
            ],
        ])['authors'];

        self::assertSame([
            $this->contributor('Onaitė, Ona', 'P1', 'author', 0),
            $this->contributor('Onaitė, Ona', 'P1', 'translator', 0),
            $this->contributor('Jonaitis, Jonas', 'P2', 'translator', 1),
        ], $authors);
    }

    /**
     * @param array{int|null, string|null} $expected
     */
    #[DataProvider('publications')]
    public function testYearAndPublisherOfASearchHit(mixed $view, array $expected): void
    {
        $hit = $this->searchHit([
            'publicationView' => $view,
        ]);

        self::assertSame($expected, [$hit['year'], $hit['publisher']]);
    }

    /**
     * @return Iterator<string, array{mixed, array{int|null, string|null}}>
     */
    public static function publications(): Iterator
    {
        yield 'empty' => ['', [null, null]];
        yield 'not text' => [['Vilnius : Alma littera, 2019'], [null, null]];
        yield 'second colon' => ['Vilnius : Alma littera : Tyto alba, 2019', [2019, 'Alma littera : Tyto alba']];
        yield 'trailing line break' => ["Vilnius : Alma littera, 2019\n", [2019, 'Alma littera']];
        yield 'year before the publisher' => ['Vilnius : 2019 Baltos lankos', [2019, 'Baltos lankos']];
        yield 'year only' => ['Vilnius : 2019', [2019, null]];
    }

    #[DataProvider('formats')]
    public function testTypeAndFormatOfASearchHit(?string $publicationFormat, string $type, ?string $format): void
    {
        $hit = $this->searchHit([
            'publicationFormat' => $publicationFormat,
        ]);

        self::assertSame([$type, $format], [$hit['type'], $hit['format']]);
    }

    /**
     * @return Iterator<string, array{string|null, string, string|null}>
     */
    public static function formats(): Iterator
    {
        yield 'sound' => ['SOUND', 'audio', 'audio'];
        yield 'electronic' => ['ELECTRONIC', 'ebook', 'ebook'];
        yield 'printed' => ['PRINTED', 'book', null];
        yield 'missing' => [null, 'book', null];
    }

    public function testAudioHintsAreReadInAnyCase(): void
    {
        self::assertSame('audio', $this->detail([
            'publicationFormat' => 'ELECTRONIC',
            'allPhysicalAttributes' => '1 MP3 failas',
        ])['type']);
    }

    #[DataProvider('notRecords')]
    public function testAnythingButARecordIsNotABook(string $json): void
    {
        self::assertSame([
            'products' => [],
            'total' => null,
        ], Parser::parseSearchResponse($json)->toArray());

        $empty = Parser::parseProductPage($json)->fields;
        self::assertSame(
            [null, false, 0, [], 'book'],
            [
                $empty['title'],
                $empty['is_book_product'],
                $empty['book_score'],
                $empty['book_score_reasons'],
                $empty['type'],
            ],
        );
    }

    /**
     * @return Iterator<string, array{string}>
     */
    public static function notRecords(): Iterator
    {
        yield 'malformed' => ['{'];
        yield 'text' => ['"results"'];
        yield 'number' => ['5'];
    }

    /**
     * @return array{name: string, libis_code: string|null, role: string, position: int}
     */
    private function contributor(string $name, ?string $code, string $role, int $position): array
    {
        return [
            'name' => $name,
            'libis_code' => $code,
            'role' => $role,
            'position' => $position,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(mixed $record): array
    {
        return Parser::parseProductPage(json_encode($record, JSON_THROW_ON_ERROR))->fields;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function searchHit(array $fields): array
    {
        return Parser::parseSearchResponse(json_encode([
            'results' => [
                'content' => [[
                    'id' => 1,
                    ...$fields,
                ]],
            ],
        ], JSON_THROW_ON_ERROR))->toArray()['products'][0];
    }
}
