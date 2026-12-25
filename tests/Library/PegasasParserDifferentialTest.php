<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Pegasas\Parser;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PegasasParserDifferentialTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures';
    private const string GOLDEN = __DIR__ . '/../golden';

    public function testGraphqlCategoryMatchesPython(): void
    {
        $this->assertMatchesGolden(
            'pegasas_graphql',
            Parser::parseCategoryPage(self::fixture('pegasas_graphql_category.json'))->toArray(),
        );
    }

    public function testLupasearchResponseMatchesPython(): void
    {
        $this->assertMatchesGolden(
            'pegasas_lupasearch',
            Parser::parseLupasearchResponse(self::fixture('pegasas_lupasearch_page1.json'))->toArray(),
        );
    }

    public function testProductPageMatchesPython(): void
    {
        $this->assertMatchesGolden(
            'pegasas_product',
            Parser::parseProductPage(self::fixture('pegasas_graphql_category.json'))->fields,
        );
    }

    public function testScanUrlRewriteMatchesPython(): void
    {
        /** @var list<array{url: string, result: mixed}> $golden */
        $golden = self::golden('pegasas_rewrite');
        foreach ($golden as $case) {
            self::assertSame(
                self::sorted($case['result']),
                self::sorted(Parser::rewriteScanUrl($case['url'])),
                "rewriteScanUrl diverged for {$case['url']}",
            );
        }
    }

    public function testANonJsonBodyIsTreatedAsThePwaShell(): void
    {

        $result = Parser::parseProductPage('<!doctype html><html><div id="root"></div></html>')->fields;

        self::assertNull($result['title']);
        self::assertFalse($result['is_book_product']);
        self::assertSame('non_book', $result['type']);
        self::assertSame(
            [[
                'key' => 'pwa_shell_no_data',
                'points' => 0,
            ]],
            $result['book_score_reasons'],
        );
    }

    public function testAnEmptyGraphqlMatchIsReportedDistinctly(): void
    {

        $result = Parser::parseProductPage('{"data":{"products":{"items":[]}}}')->fields;

        self::assertSame(
            [[
                'key' => 'graphql_no_match',
                'points' => 0,
            ]],
            $result['book_score_reasons'],
        );
    }

    public function testPegasasHasNoSitemap(): void
    {
        self::assertSame([], Parser::parseSitemapUrls('<urlset><url><loc>x</loc></url></urlset>'));
    }

    public function testAudioWinsOverEveryOtherFlag(): void
    {
        self::assertSame('audio', Parser::deriveBookType(true, true, true, true));
    }

    #[DataProvider('audioProductNames')]
    public function testOnlyAudiobooksAreKeptFromTheAudioCategory(string $name, bool $kept): void
    {
        $listed = Parser::parseLupasearchResponse((string) json_encode([
            'total' => 1,
            'items' => [
                [
                    'name' => $name,
                    'url' => '/x-1/',
                    'is_book' => 1,
                    'is_audio_book' => 1,
                    'category_ids' => [9920, 9922],
                ],
            ],
        ]))->toArray();
        $graphql = Parser::parseCategoryPage((string) json_encode([
            'data' => [
                'products' => [
                    'total_count' => 1,
                    'items' => [
                        [
                            'name' => $name,
                            'url_key' => 'x-1',
                            'is_book' => 1,
                            'is_audio_book' => 1,
                        ],
                    ],
                ],
            ],
        ]))->toArray();

        self::assertSame($kept ? ['audio'] : [], array_column($listed['products'], 'type'));
        self::assertSame($kept ? ['audio'] : [], array_column($graphql['products'], 'type'));
        self::assertSame(1, $listed['total']);
    }

    public static function audioProductNames(): Iterator
    {
        yield 'audiobook' => ['Baimė ir drebėjimas. Audioknyga', true];
        yield 'lowercase' => ['Baimė ir drebėjimas. audioknyga', true];
        yield 'podcast' => ['MAMOS BE DRAMOS. Apie etiketą, taisykles ir pagarbą aplinkai', false];
        yield 'training' => ['AUDIO MOKYMAI. Kaip spręsti konfliktus poroje?', false];
    }

    #[DataProvider('magnetNames')]
    public function testMagneticCarSignsAreDroppedButMagnetBooksAreKept(string $name, bool $kept): void
    {
        $category = [[
            'id' => 5838,
            'name' => 'Negrožinė literatūra',
        ]];
        $listed = Parser::parseLupasearchResponse((string) json_encode([
            'total' => 1,
            'items' => [
                [
                    'name' => $name,
                    'url' => '/x-1/',
                    'is_book' => 0,
                    'category_ids' => [5107],
                ],
            ],
        ]))->toArray();
        $graphql = Parser::parseCategoryPage((string) json_encode([
            'data' => [
                'products' => [
                    'total_count' => 1,
                    'items' => [
                        [
                            'name' => $name,
                            'url_key' => 'x-1',
                            'is_book' => false,
                            'categories' => $category,
                        ],
                    ],
                ],
            ],
        ]))->toArray();

        self::assertCount($kept ? 1 : 0, $listed['products']);
        self::assertCount($kept ? 1 : 0, $graphql['products']);
    }

    public static function magnetNames(): Iterator
    {
        yield 'sticker' => ['Magnetinis lipdukas " Mokomasis "', false];
        yield 'sign' => ['Magnetinis ženklas "Mokomasis"', false];
        yield 'learner leaf' => ['Magnetinis Klevo lapas', false];
        yield 'alphabet book' => ['Magnetinis raidynas. TAI BENT ABĖCĖLĖ!', true];
        yield 'board book' => ['Ūkyje. Su 25 magnetukais', true];
        yield 'novel' => ['Magnetinė sala', true];
    }

    public function testCategoryEvidenceOverridesAFalseIsBookFlag(): void
    {

        self::assertSame(
            'book',
            Parser::deriveBookType(false, false, false, hasBookCategory: true),
        );
        self::assertSame('non_book', Parser::deriveBookType(false, false, false, false));
    }

    #[DataProvider('bookCategoryNames')]
    public function testBookCategorySubstringsAreDiacriticInsensitive(string $name, bool $expected): void
    {
        self::assertSame($expected, Parser::categoriesIndicateBook([$name]));
    }

    public static function bookCategoryNames(): Iterator
    {
        yield 'knygos' => ['Knygos', true];
        yield 'grozine with diacritics' => ['Grožinė literatūra', true];
        yield 'mokslo literatura' => ['Mokslo literatūra', true];
        yield 'vadoveliai' => ['Vadovėliai', true];
        yield 'pratybos' => ['Pratybos', true];
        yield 'cosmetics' => ['Kosmetika', false];
        yield 'toys' => ['Žaislai', false];
        yield 'stationery' => ['Raštinės prekės', false];
    }

    #[DataProvider('isbnCases')]
    public function testIsbnCoercion(string $raw, ?string $expected): void
    {
        self::assertSame($expected, Parser::coerceIsbn($raw));
    }

    public static function isbnCases(): Iterator
    {
        yield 'valid isbn13' => ['9789955082484', '9789955082484'];
        yield 'hyphenated' => ['978-9955-08-248-4', '9789955082484'];
        yield 'isbn10 bad check digit' => ['9955082484', '9789955082484'];
        yield 'valid isbn10' => ['0306406152', '9780306406157'];
        yield 'non bookland ean' => ['4010070612345', null];
        yield 'garbage' => ['not-an-isbn', null];
        yield 'empty' => ['', null];
    }

    private function assertMatchesGolden(string $name, mixed $actual): void
    {
        self::assertSame(self::sorted(self::golden($name)), self::sorted($actual));
    }

    private static function golden(string $name): mixed
    {
        return json_decode(
            (string) file_get_contents(self::GOLDEN . "/{$name}.json"),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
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
