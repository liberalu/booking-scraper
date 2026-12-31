<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Ibiblioteka\Parser;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Typed;

final class IbibliotekaParserDifferentialTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/ibiblioteka';
    private const string GOLDEN = __DIR__ . '/../golden';

    public function testSearchResponseMatchesPython(): void
    {
        $this->assertMatchesGolden(
            'ibiblioteka_search',
            Parser::parseSearchResponse(self::fixture('search_response.json'))->toArray(),
        );
    }

    public function testTranslatedBookDetailMatchesPython(): void
    {
        $this->assertMatchesGolden(
            'ibiblioteka_translated',
            Parser::parseProductPage(self::fixture('product_detail_translated.json'))->fields,
            [
                'language' => 'lietuvių',
                'translated_from' => ['anglų'],
            ],
        );
    }

    public function testAudiobookDetailMatchesPython(): void
    {
        $this->assertMatchesGolden(
            'ibiblioteka_audio',
            Parser::parseProductPage(self::fixture('product_detail_audio.json'))->fields,
            [
                'language' => 'lietuvių',
            ],
        );
    }

    public function testScanUrlRewriteMatchesPython(): void
    {
        /** @var list<array{url: string, result: array<string, mixed>}> $golden */
        $golden = json_decode(Typed::file(self::GOLDEN . '/ibiblioteka_rewrite.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($golden as $case) {
            self::assertSame(
                self::sorted($case['result']),
                self::sorted(Parser::rewriteScanUrl($case['url'])),
                "rewriteScanUrl diverged for {$case['url']}",
            );
        }
    }

    public function testCategoryPageIsAnAliasForTheSearchResponse(): void
    {

        self::assertSame(
            Parser::parseSearchResponse(self::fixture('search_response.json'))->toArray(),
            Parser::parseCategoryPage(self::fixture('search_response.json'))->toArray(),
        );
    }

    public function testRecordsAreTaggedForTheCanonicalBranch(): void
    {

        $result = Parser::parseProductPage(self::fixture('product_detail_translated.json'))->fields;

        self::assertSame('book', $result['_emit_as']);
        self::assertSame('ibiblioteka', $result['data_source']);
        self::assertTrue($result['is_book_product']);
        self::assertArrayNotHasKey('price', $result);
    }

    public function testElectronicWithAnAudioDescriptionIsAudio(): void
    {

        $result = Parser::parseProductPage(json_encode([
            'publicationFormat' => 'ELECTRONIC',
            'allPhysicalAttributes' => '1 mp3 failas (9 val., 25 min.)',
        ], JSON_THROW_ON_ERROR))->fields;

        self::assertSame('audio', $result['type']);
        self::assertNull($result['pages'], 'an audiobook must not carry a page count');
        self::assertNotNull($result['duration']);
    }

    public function testElectronicWithoutAudioHintsIsAnEbook(): void
    {
        $result = Parser::parseProductPage(json_encode([
            'publicationFormat' => 'ELECTRONIC',
            'allPhysicalAttributes' => '1 elektroninis failas',
        ], JSON_THROW_ON_ERROR))->fields;

        self::assertSame('ebook', $result['type']);
    }

    public function testPrintedBindingIsReadFromThePhysicalDescription(): void
    {
        foreach ([
            '312 p. : kietais viršeliais' => 'book',
            '288 p. : minkštais viršeliais' => 'book',
            '200 p.' => 'book',
        ] as $physical => $expectedType) {
            $result = Parser::parseProductPage(json_encode([
                'publicationFormat' => 'PRINTED',
                'allPhysicalAttributes' => $physical,
            ], JSON_THROW_ON_ERROR))->fields;

            self::assertSame($expectedType, $result['type']);
        }
    }

    public function testPageCountAndDimensionsComeOutOfOneField(): void
    {
        $result = Parser::parseProductPage(json_encode([
            'publicationFormat' => 'PRINTED',
            'allPhysicalAttributes' => '312 p. : iliustr. ; 21 cm',
        ], JSON_THROW_ON_ERROR))->fields;

        self::assertSame(312, $result['pages']);
        self::assertSame('21 cm', $result['dimensions']);
    }

    public function testMultipartWorksExposeTheirVolumeUrls(): void
    {

        $result = Parser::parseProductPage(json_encode([
            'code' => 'C1B0000814700',
            'multipart' => true,
            'parts' => [[
                'code' => 'C1B0000814701',
            ], [
                'code' => 'C1B0000814702',
            ]],
        ], JSON_THROW_ON_ERROR))->fields;

        self::assertSame([
            'https://ibiblioteka.lt/metis-api/bibliographic-records/public/C1B0000814701',
            'https://ibiblioteka.lt/metis-api/bibliographic-records/public/C1B0000814702',
        ], $result['_part_urls']);
    }

    public function testASinglePartRecordExposesNoVolumeUrls(): void
    {
        $result = Parser::parseProductPage(json_encode([
            'code' => 'C1B0000814700',
            'multipart' => false,
            'parts' => [[
                'code' => 'ignored',
            ]],
        ], JSON_THROW_ON_ERROR))->fields;

        self::assertSame([], $result['_part_urls']);
    }

    public function testContributorsGetARoleAndAPerRolePosition(): void
    {
        $result = Parser::parseProductPage(json_encode([
            'authorViews' => [[
                'value' => 'Primary Author',
                'code' => 'A1',
            ]],
            'persons' => [
                [
                    'name' => 'A Translator',
                    'code' => 'T1',
                    'types' => [[
                        'code' => '730',
                    ]],
                ],
                [
                    'name' => 'A Narrator',
                    'code' => 'N1',
                    'types' => [[
                        'code' => '550',
                    ]],
                ],
            ],
        ], JSON_THROW_ON_ERROR))->fields;

        self::assertSame([
            [
                'name' => 'Primary Author',
                'libis_code' => 'A1',
                'role' => 'author',
                'position' => 0,
            ],
            [
                'name' => 'A Translator',
                'libis_code' => 'T1',
                'role' => 'translator',
                'position' => 0,
            ],
            [
                'name' => 'A Narrator',
                'libis_code' => 'N1',
                'role' => 'narrator',
                'position' => 0,
            ],
        ], $result['authors']);
    }

    public function testTheRenamedTitleltNameFieldIsRead(): void
    {

        $result = Parser::parseProductPage(json_encode([
            'authorViews' => [[
                'titleLt' => 'Maceina, Antanas',
                'code' => 'A1',
            ]],
            'persons' => [
                [
                    'titleLt' => 'Karpauskaite, Gabija',
                    'code' => 'T1',
                    'types' => [[
                        'code' => '730',
                    ]],
                ],
            ],
        ], JSON_THROW_ON_ERROR))->fields;

        self::assertSame([
            [
                'name' => 'Maceina, Antanas',
                'libis_code' => 'A1',
                'role' => 'author',
                'position' => 0,
            ],
            [
                'name' => 'Karpauskaite, Gabija',
                'libis_code' => 'T1',
                'role' => 'translator',
                'position' => 0,
            ],
        ], $result['authors']);
    }

    public function testAPersonListedTwiceInOneRoleAppearsOnce(): void
    {
        $result = Parser::parseProductPage(json_encode([
            'authorViews' => [[
                'value' => 'Same Person',
                'code' => 'P1',
            ]],
            'persons' => [
                [
                    'name' => 'Same Person',
                    'code' => 'P1',
                    'types' => [[
                        'code' => '070',
                    ]],
                ],
            ],
        ], JSON_THROW_ON_ERROR))->fields;

        self::assertCount(1, Typed::array($result['authors']));
    }

    public function testUnknownRoleCodesAreIgnored(): void
    {
        $result = Parser::parseProductPage(json_encode([
            'persons' => [
                [
                    'name' => 'Mystery Role',
                    'code' => 'X1',
                    'types' => [[
                        'code' => '999',
                    ]],
                ],
            ],
        ], JSON_THROW_ON_ERROR))->fields;

        self::assertSame([], $result['authors']);
    }

    public function testPublisherAndYearAreSplitOutOfPublicationView(): void
    {
        $result = Parser::parseSearchResponse(json_encode([
            'results' => [
                'content' => [[
                    'id' => 1,
                    'titleView' => 'A Book',
                    'publicationView' => 'Vilnius : Alma littera, 2022',
                ]],
            ],
        ], JSON_THROW_ON_ERROR))->toArray();

        $product = $result['products'][0];
        self::assertSame(2022, $product['year']);
        self::assertSame('Alma littera', $product['publisher']);
    }

    public function testAPublicationViewWithoutAColonYieldsNoPublisher(): void
    {
        $result = Parser::parseSearchResponse(json_encode([
            'results' => [
                'content' => [[
                    'id' => 1,
                    'titleView' => 'A Book',
                    'publicationView' => '2022',
                ]],
            ],
        ], JSON_THROW_ON_ERROR))->toArray();

        self::assertSame(2022, $result['products'][0]['year']);
        self::assertNull($result['products'][0]['publisher']);
    }

    public function testRecordsWithoutAnIdAreSkipped(): void
    {

        $result = Parser::parseSearchResponse(json_encode([
            'results' => [
                'content' => [
                    [
                        'titleView' => 'No id',
                    ],
                    [
                        'id' => 7,
                        'titleView' => 'Has id',
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR))->toArray();

        self::assertCount(1, $result['products']);
        self::assertStringEndsWith('/7', Typed::string($result['products'][0]['url']));
    }

    public function testMalformedJsonYieldsEmptyResults(): void
    {
        self::assertSame([
            'products' => [],
            'total' => null,
        ], Parser::parseSearchResponse('nope')->toArray());

        $empty = Parser::parseProductPage('nope')->fields;
        self::assertFalse($empty['is_book_product']);
        self::assertNull($empty['title']);
    }

    public function testLanguagesAreKeptWhenTheApiGivesOnlyTheirNames(): void
    {
        $parsed = Parser::parseProductPage(json_encode([
            'title' => 'T',
            'languages' => [[
                'nameLt' => 'lenkų',
                'nameEn' => 'Polish',
            ], [
                'nameLt' => 'anglų',
                'nameEn' => 'English',
            ]],
            'translatedFromLanguages' => [[
                'nameLt' => 'lietuvių',
                'nameEn' => 'Lithuanian',
            ]],
        ], JSON_THROW_ON_ERROR))->fields;

        self::assertSame('lenkų', $parsed['language']);
        self::assertSame(['lietuvių'], $parsed['translated_from']);
    }

    public function testLanguagesTheApiLeavesOutComeFromTheRecord(): void
    {
        $line = static fn (string $code, string $value): array => [
            [
                'style' => 'unimarc-subfield',
                'text' => $code,
            ],
            [
                'style' => 'unimarc-text',
                'text' => $value,
            ],
        ];
        $item = Parser::parseProductPage(json_encode([
            'title' => 'Mažasis kurmis',
            'languages' => [[
                'nameLt' => 'čekų',
            ], [
                'nameLt' => 'anglų',
            ]],
            'translatedFromLanguages' => null,
            'unimarcContentHtml' => [
                'htmlLines' => [[
                    'htmlFragments' => [
                        [
                            'style' => 'unimarc-field',
                            'text' => '101',
                        ],
                        ...$line('$a', 'cze'),
                        ...$line('$a', 'slo'),
                        ...$line('$c', 'dut'),
                    ],
                ]],
            ],
        ], JSON_THROW_ON_ERROR))->fields;

        self::assertSame(['čekų', 'anglų', 'slovakų'], $item['languages'] ?? null);
        self::assertSame(['olandų'], $item['translated_from'] ?? null);
    }

    public function testEveryLanguageTheEditionAndTheWorkAreKept(): void
    {
        $parsed = Parser::parseProductPage(json_encode([
            'title' => 'Eragonas',
            'languages' => [[
                'nameLt' => 'prancūzų',
            ], [
                'nameLt' => 'anglų',
            ]],
            'editionInfoView' => '8-asis leid.',
            'workAuthority' => [[
                'code' => 'LNB:DD+q;=BZ',
                'titleLt' => 'Eragon (Eragonas). Jaunimo literatūra',
            ]],
        ], JSON_THROW_ON_ERROR))->fields;

        self::assertSame('prancūzų', $parsed['language']);
        self::assertSame(['prancūzų', 'anglų'], $parsed['languages']);
        self::assertSame('8-asis leid.', $parsed['edition']);
        self::assertSame('LNB:DD+q;=BZ', $parsed['work_code']);
        self::assertSame('Eragon (Eragonas). Jaunimo literatūra', $parsed['work_title']);
    }

    public function testACollectionOfSeveralWorksIsAnEditionOfNone(): void
    {
        $parsed = Parser::parseProductPage(json_encode([
            'title' => 'Rinkinys',
            'workAuthority' => [[
                'code' => 'A',
                'titleLt' => 'Pirmas',
            ], [
                'code' => 'B',
                'titleLt' => 'Antras',
            ]],
        ], JSON_THROW_ON_ERROR))->fields;

        self::assertNull($parsed['work_code']);
        self::assertNull($parsed['work_title']);
    }

    public function testASoundRecordingIsAnAudiobookWithADuration(): void
    {
        $parsed = Parser::parseProductPage(json_encode([
            'title' => 'T',
            'publicationFormat' => 'SOUND',
            'allPhysicalAttributes' => '1 mp3 failas (3 val., 4 min., 29 sek.) : stereo',
        ], JSON_THROW_ON_ERROR))->fields;

        self::assertSame('audio', $parsed['type']);
        self::assertSame('3 val., 4 min., 29 sek.', $parsed['duration']);
        self::assertNull($parsed['pages']);
    }

    public function testTheSummaryIsKeptWhenItComesAsAList(): void
    {
        $describe = static fn (mixed $summary): mixed => Parser::parseProductPage(
            json_encode([
                'title' => 'T',
                'summary' => $summary,
            ], JSON_THROW_ON_ERROR),
        )->fields['description'];

        self::assertSame("Pirma.\n\nAntra.", $describe(['Pirma.', '', 'Antra.']));
        self::assertSame('Tekstas.', $describe('Tekstas.'));
        self::assertNull($describe([]));
    }

    #[DataProvider('extents')]
    public function testPageCountIsReadPastTheUnnumberedPages(string $extent, ?int $pages): void
    {
        $parsed = Parser::parseProductPage(json_encode([
            'title' => 'T',
            'publicationFormat' => 'PRINTED',
            'allPhysicalAttributes' => $extent,
        ], JSON_THROW_ON_ERROR))->fields;

        self::assertSame($pages, $parsed['pages']);
    }

    /**
     * @return Iterator<int, array{string, int|null}>
     */
    public static function extents(): Iterator
    {
        yield ['122 p. ; 21 cm', 122];
        yield ['173, [2] p. : iliustr. ; 26 cm', 173];
        yield ['314,[2] p.', 314];
        yield ['[8], 195, [2] p.', 195];
        yield ['187, 3] p.', 187];
        yield ['[218] p. : iliustr. ; 15 cm + 1 CD', 218];
        yield ['411 с.', 411];
        yield ['137, [1] p. : iliustr. + dodatek nutowy (47, [1] p.)', 137];
        yield ['1 diskas (75 min., 44 sek.) + 1 lapelis (sulankst. į [4] p.)', null];
        yield ['xix, 120, [15] žml. lap. : žml.', null];
        yield ['2 t.', null];
    }

    /**
     * @param array<string, mixed> $corrected fields Python lost, so the frozen file has them as null
     */
    private function assertMatchesGolden(string $name, mixed $actual, array $corrected = []): void
    {
        $golden = Typed::json(Typed::file(self::GOLDEN . "/{$name}.json"));

        foreach ($corrected as $field => $value) {
            self::assertNull($golden[$field]);
            $golden[$field] = $value;
        }
        if (is_array($actual)) {
            // Added after the goldens were frozen.
            $actual = array_diff_key($actual, array_flip([
                'languages', 'edition', 'work_code', 'work_title', 'original_title', 'binding', 'unimarc',
                'parent_libis_code', 'parent_record_code', 'volume_citation',
            ]));
        }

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
