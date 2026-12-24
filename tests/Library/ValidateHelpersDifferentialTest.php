<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Support\ValidationRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Typed;

/**
 * @phpstan-type Golden array{tokenize: list<array{input: string, tokens: list<string>}>, slug_title: list<array{slug: string, title: string, should_flag: bool, diacritic_lossy: bool}>, non_book_title: list<array{title: string, result: bool}>, non_book_categories: list<array{categories: list<string>, result: bool}>, url_alias: list<array{canon: string, alias: string, genuine: bool}>}
 */
final class ValidateHelpersDifferentialTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function tokenizeCases(): iterable
    {
        foreach (self::golden()['tokenize'] as $i => $case) {
            yield "case {$i}: " . mb_substr($case['input'], 0, 40) => [
                $case['input'],
                $case['tokens'],
            ];
        }
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('tokenizeCases')]
    public function testTokenizeMatchesPython(string $input, array $expected): void
    {
        $tokens = ValidationRules::tokenize($input);

        sort($tokens, SORT_STRING);

        self::assertSame($expected, $tokens);
    }

    /**
     * @return iterable<string, array{string, string, bool, bool}>
     */
    public static function slugTitleCases(): iterable
    {
        foreach (self::golden()['slug_title'] as $i => $case) {
            yield "case {$i}: " . mb_substr($case['slug'], 0, 40) => [
                $case['slug'],
                $case['title'],
                $case['should_flag'],
                $case['diacritic_lossy'],
            ];
        }
    }

    #[DataProvider('slugTitleCases')]
    public function testSlugPredicatesMatchPython(
        string $slug,
        string $title,
        bool $shouldFlag,
        bool $lossy,
    ): void {
        self::assertSame(
            $shouldFlag,
            ValidationRules::shouldFlagSlugTitle($slug, $title),
            'shouldFlagSlugTitle diverged',
        );
        self::assertSame(
            $lossy,
            ValidationRules::looksDiacriticLossy($slug, $title),
            'looksDiacriticLossy diverged',
        );
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function nonBookTitleCases(): iterable
    {
        foreach (self::golden()['non_book_title'] as $i => $case) {
            yield "case {$i}" => [$case['title'], $case['result']];
        }
    }

    #[DataProvider('nonBookTitleCases')]
    public function testNonBookTitleMatchesPython(string $title, bool $expected): void
    {
        self::assertSame($expected, ValidationRules::titleIndicatesNonBook($title));
    }

    /**
     * @return iterable<string, array{list<string>, bool}>
     */
    public static function nonBookCategoryCases(): iterable
    {
        foreach (self::golden()['non_book_categories'] as $i => $case) {
            yield "case {$i}" => [$case['categories'], $case['result']];
        }
    }

    /**
     * @param list<string> $categories
     */
    #[DataProvider('nonBookCategoryCases')]
    public function testNonBookCategoriesMatchPython(array $categories, bool $expected): void
    {
        self::assertSame($expected, ValidationRules::categoriesIndicateNonBook($categories));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function urlAliasCases(): iterable
    {
        foreach (self::golden()['url_alias'] as $i => $case) {
            yield "case {$i}" => [
                $case['canon'],
                $case['alias'],
                $case['genuine'],
            ];
        }
    }

    #[DataProvider('urlAliasCases')]
    public function testUrlAliasMatchesPython(string $canon, string $alias, bool $expected): void
    {
        self::assertSame($expected, ValidationRules::isGenuineUrlAlias($canon, $alias));
    }

    public function testDiacriticLossSignature(): void
    {
        self::assertTrue(
            ValidationRules::looksDiacriticLossy('kale-du-pu-ga-2196148', 'Kalėdų pūga'),
            'fragment re-merge is the smoking gun',
        );
        self::assertFalse(
            ValidationRules::looksDiacriticLossy('kaledu-puga', 'Kalėdų pūga'),
            'correct transliteration must not flag',
        );
        self::assertFalse(
            ValidationRules::looksDiacriticLossy('kaledu-puga-2-as-leidimas', 'Kalėdų pūga'),
            'extra slug text is not fragmentation',
        );
        self::assertFalse(
            ValidationRules::looksDiacriticLossy('kale-du-pu-ga', 'Kalėdų pūga…'),
            'a truncated title cannot be judged',
        );
    }

    /**
     * @return Golden
     */
    private static function golden(): array
    {
        /** @var Golden $golden */
        $golden = Typed::json(Typed::file(__DIR__ . '/../golden/validate_predicates.json'));

        return $golden;
    }
}
