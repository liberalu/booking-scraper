<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Pegasas\Parser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PegasasParserDifferentialTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/../fixtures';

    private const string GOLDEN = __DIR__.'/../golden';

    public function test_graphql_category_matches_python(): void
    {
        $this->assertMatchesGolden(
            'pegasas_graphql',
            Parser::parseCategoryPage(self::fixture('pegasas_graphql_category.json'))
        );
    }

    public function test_lupasearch_response_matches_python(): void
    {
        $this->assertMatchesGolden(
            'pegasas_lupasearch',
            Parser::parseLupasearchResponse(self::fixture('pegasas_lupasearch_page1.json'))
        );
    }

    public function test_product_page_matches_python(): void
    {
        $this->assertMatchesGolden(
            'pegasas_product',
            Parser::parseProductPage(self::fixture('pegasas_graphql_category.json'))
        );
    }

    public function test_scan_url_rewrite_matches_python(): void
    {
        $golden = self::golden('pegasas_rewrite');
        foreach ($golden as $case) {
            self::assertSame(
                self::sorted($case['result']),
                self::sorted(Parser::rewriteScanUrl($case['url'])),
                "rewriteScanUrl diverged for {$case['url']}"
            );
        }
    }

    public function test_a_non_json_body_is_treated_as_the_pwa_shell(): void
    {

        $result = Parser::parseProductPage('<!doctype html><html><div id="root"></div></html>');

        self::assertNull($result['title']);
        self::assertFalse($result['is_book_product']);
        self::assertSame('non_book', $result['type']);
        self::assertSame(
            [['key' => 'pwa_shell_no_data', 'points' => 0]],
            $result['book_score_reasons']
        );
    }

    public function test_an_empty_graphql_match_is_reported_distinctly(): void
    {

        $result = Parser::parseProductPage('{"data":{"products":{"items":[]}}}');

        self::assertSame(
            [['key' => 'graphql_no_match', 'points' => 0]],
            $result['book_score_reasons']
        );
    }

    public function test_pegasas_has_no_sitemap(): void
    {
        self::assertSame([], Parser::parseSitemapUrls('<urlset><url><loc>x</loc></url></urlset>'));
    }

    public function test_audio_wins_over_every_other_flag(): void
    {
        self::assertSame('audio', Parser::deriveBookType(true, true, true, true));
    }

    #[DataProvider('audioProductNames')]
    public function test_only_audiobooks_are_kept_from_the_audio_category(string $name, bool $kept): void
    {
        $listed = Parser::parseLupasearchResponse((string) json_encode(['total' => 1, 'items' => [
            ['name' => $name, 'url' => '/x-1/', 'is_book' => 1, 'is_audio_book' => 1, 'category_ids' => [9920, 9922]],
        ]]));
        $graphql = Parser::parseCategoryPage((string) json_encode(['data' => ['products' => ['total_count' => 1, 'items' => [
            ['name' => $name, 'url_key' => 'x-1', 'is_book' => 1, 'is_audio_book' => 1],
        ]]]]));

        self::assertSame($kept ? ['audio'] : [], array_column($listed['products'], 'type'));
        self::assertSame($kept ? ['audio'] : [], array_column($graphql['products'], 'type'));
        self::assertSame(1, $listed['total']);
    }

    public static function audioProductNames(): array
    {
        return [
            'audiobook' => ['Baimė ir drebėjimas. Audioknyga', true],
            'lowercase' => ['Baimė ir drebėjimas. audioknyga', true],
            'podcast' => ['MAMOS BE DRAMOS. Apie etiketą, taisykles ir pagarbą aplinkai', false],
            'training' => ['AUDIO MOKYMAI. Kaip spręsti konfliktus poroje?', false],
        ];
    }

    #[DataProvider('magnetNames')]
    public function test_magnetic_car_signs_are_dropped_but_magnet_books_are_kept(string $name, bool $kept): void
    {
        $category = [['id' => 5838, 'name' => 'Negrožinė literatūra']];
        $listed = Parser::parseLupasearchResponse((string) json_encode(['total' => 1, 'items' => [
            ['name' => $name, 'url' => '/x-1/', 'is_book' => 0, 'category_ids' => [5107]],
        ]]));
        $graphql = Parser::parseCategoryPage((string) json_encode(['data' => ['products' => ['total_count' => 1, 'items' => [
            ['name' => $name, 'url_key' => 'x-1', 'is_book' => false, 'categories' => $category],
        ]]]]));

        self::assertCount($kept ? 1 : 0, $listed['products']);
        self::assertCount($kept ? 1 : 0, $graphql['products']);
    }

    public static function magnetNames(): array
    {
        return [
            'sticker' => ['Magnetinis lipdukas " Mokomasis "', false],
            'sign' => ['Magnetinis ženklas "Mokomasis"', false],
            'learner leaf' => ['Magnetinis Klevo lapas', false],
            'alphabet book' => ['Magnetinis raidynas. TAI BENT ABĖCĖLĖ!', true],
            'board book' => ['Ūkyje. Su 25 magnetukais', true],
            'novel' => ['Magnetinė sala', true],
        ];
    }

    public function test_category_evidence_overrides_a_false_is_book_flag(): void
    {

        self::assertSame(
            'book',
            Parser::deriveBookType(false, false, false, hasBookCategory: true)
        );
        self::assertSame('non_book', Parser::deriveBookType(false, false, false, false));
    }

    #[DataProvider('bookCategoryNames')]
    public function test_book_category_substrings_are_diacritic_insensitive(string $name, bool $expected): void
    {
        self::assertSame($expected, Parser::categoriesIndicateBook([$name]));
    }

    public static function bookCategoryNames(): array
    {
        return [
            'knygos' => ['Knygos', true],
            'grozine with diacritics' => ['Grožinė literatūra', true],
            'mokslo literatura' => ['Mokslo literatūra', true],
            'vadoveliai' => ['Vadovėliai', true],
            'pratybos' => ['Pratybos', true],
            'cosmetics' => ['Kosmetika', false],
            'toys' => ['Žaislai', false],
            'stationery' => ['Raštinės prekės', false],
        ];
    }

    #[DataProvider('isbnCases')]
    public function test_isbn_coercion(string $raw, ?string $expected): void
    {
        self::assertSame($expected, Parser::coerceIsbn($raw));
    }

    public static function isbnCases(): array
    {
        return [
            'valid isbn13' => ['9789955082484', '9789955082484'],
            'hyphenated' => ['978-9955-08-248-4', '9789955082484'],

            'isbn10 bad check digit' => ['9955082484', '9789955082484'],
            'valid isbn10' => ['0306406152', '9780306406157'],

            'non bookland ean' => ['4010070612345', null],
            'garbage' => ['not-an-isbn', null],
            'empty' => ['', null],
        ];
    }

    private function assertMatchesGolden(string $name, mixed $actual): void
    {
        self::assertSame(self::sorted(self::golden($name)), self::sorted($actual));
    }

    private static function golden(string $name): mixed
    {
        return json_decode(
            (string) file_get_contents(self::GOLDEN."/{$name}.json"),
            true,
            flags: JSON_THROW_ON_ERROR
        );
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map([self::class, 'sorted'], $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(self::FIXTURES.'/'.$name);
    }
}
