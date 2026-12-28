<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Support\ValidationRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValidationRulesTest extends TestCase
{
    /**
     * @return iterable<string, array{string|null, list<string>}>
     */
    public static function tokens(): iterable
    {
        yield 'repeated words' => ['Diena po dienos, diena', ['diena', 'po', 'dienos']];
        yield 'repeat in the middle' => ['a b a c', ['a', 'b', 'c']];
        yield 'diacritics' => ['Kalėdų pūga 2', ['kaledu', 'puga', '2']];
        yield 'no latin letters' => ['Война', []];
        yield 'empty' => ['', []];
        yield 'null' => [null, []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('tokens')]
    public function testTokenizeListsDistinctFoldedWords(?string $value, array $expected): void
    {
        self::assertSame($expected, ValidationRules::tokenize($value));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function urls(): iterable
    {
        yield 'path' => ['https://vaga.lt/knygos/kaledu-puga', 'kaledu-puga'];
        yield 'trailing slash' => ['https://vaga.lt/kaledu-puga/', 'kaledu-puga'];
        yield 'bare slug' => ['kaledu-puga', 'kaledu-puga'];
    }

    #[DataProvider('urls')]
    public function testSlugIsTheLastPathSegment(string $url, string $slug): void
    {
        self::assertSame($slug, ValidationRules::slugFromUrl($url));
    }

    /**
     * @return iterable<string, array{string|null, string|null, bool}>
     */
    public static function slugTitles(): iterable
    {
        yield 'nothing in common' => ['flirto-pradziamokslis', 'Kvepalų pasaulis', true];
        yield 'one shared word' => ['kvepalu-istorija', 'Kvepalų pasaulis', false];
        yield 'word with a disambiguating digit' => ['kvepalai2', 'Kvepalai', false];
        yield 'query string without a value' => ['index.php?produktas', 'Kvepalų pasaulis', false];
        yield 'parameter without a query mark' => ['id=12', 'Kvepalų pasaulis', false];
        yield 'product number instead of a slug' => ['000000000011002172', 'Amžinybė manęs nejaudina', false];
        yield 'letters with diacritics dropped' => ['73-jros-zvaigzd.html', 'Jūros žvaigždė', false];
        yield 'slug without words' => ['---', 'Kvepalų pasaulis', false];
        yield 'title without latin words' => ['voina-i-mir', 'Война и мир', false];
        yield 'empty slug' => ['', 'Kvepalų pasaulis', false];
        yield 'empty title' => ['kvepalu-pasaulis', '', false];
        yield 'no slug' => [null, 'Kvepalų pasaulis', false];
        yield 'no title' => ['kvepalu-pasaulis', null, false];
    }

    #[DataProvider('slugTitles')]
    public function testFlagsASlugSharingNoWordWithTheTitle(?string $slug, ?string $title, bool $flagged): void
    {
        self::assertSame($flagged, ValidationRules::shouldFlagSlugTitle($slug, $title));
    }

    /**
     * @return iterable<string, array{string|null, string|null, bool}>
     */
    public static function lossySlugs(): iterable
    {
        yield 'every word split' => ['kale-du-pu-ga', 'Kalėdų pūga', true];
        yield 'only two pieces, four letters' => ['pu-ga', 'Pūga', true];
        yield 'split after another word' => ['balta-pu-ga', 'Balta pūga', true];
        yield 'split before another word' => ['pu-ga-balta', 'Pūga balta', true];
        yield 'transliterated' => ['kaledu-puga', 'Kalėdų pūga', false];
        yield 'one word' => ['puga', 'Pūga', false];
        yield 'whole word present besides its pieces' => ['puga-pu-ga', 'Pūga', false];
        yield 'word too short to judge' => ['su-o', 'Šuo', false];
        yield 'short word before a split one' => ['si-pu-ga', 'Šį pūga', true];
        yield 'intact word before a split one' => ['kaledu-pu-ga', 'Kalėdų pūga', true];
        yield 'only a plain word is split' => ['ziema-na-mai', 'Žiema namai', false];
        yield 'no diacritics in the title' => ['na-mai', 'Namai', false];
        yield 'decomposed diacritics in the title' => ['pu-ga', "Pu\u{0304}ga", true];
        yield 'trailing slash' => ['pu-ga/', 'Pūga', true];
        yield 'leading slash' => ['/pu-ga', 'Pūga', true];
        yield 'sku suffix' => ['pu-ga-12345', 'Pūga', true];
        yield 'uppercase slug' => ['PU-GA', 'Pūga', true];
        yield 'uppercase slug with a unicode compatibility letter' => ["A-\u{212A}IS", 'Ąkis', true];
        yield 'number before the pieces' => ['balta-2-pu-ga', 'Balta 2 pūga', true];
        yield 'number between the pieces' => ['pu-2-ga', 'Pūga', true];
        yield 'piece starting with a digit' => ['pu-2x-ga', 'Pūga', true];
        yield 'piece ending with a digit' => ['pu-x2-ga', 'Pūga', true];
        yield 'letter kept with its diacritic between the pieces' => ['pu-ė-ga', 'Pūga', false];
        yield 'title cut by the shop' => ['kale-du-pu-ga', 'Kalėdų pūga…', false];
        yield 'empty slug' => ['', 'Pūga', false];
        yield 'empty title' => ['pu-ga', '', false];
        yield 'no slug' => [null, 'Pūga', false];
        yield 'no title' => ['pu-ga', null, false];
    }

    #[DataProvider('lossySlugs')]
    public function testDetectsASlugSplitAtItsDiacritics(?string $slug, ?string $title, bool $lossy): void
    {
        self::assertSame($lossy, ValidationRules::looksDiacriticLossy($slug, $title));
    }

    /**
     * @return iterable<string, array{list<string>|null, bool}>
     */
    public static function categories(): iterable
    {
        yield 'toys' => [['Knygos', 'Žaislai'], true];
        yield 'stationery' => [['Raštinės prekės'], true];
        yield 'books' => [['Knygos', 'Romanai'], false];
        yield 'none' => [[], false];
        yield 'unknown' => [null, false];
    }

    /**
     * @param list<string>|null $categories
     */
    #[DataProvider('categories')]
    public function testRecognisesNonBookCategories(?array $categories, bool $nonBook): void
    {
        self::assertSame($nonBook, ValidationRules::categoriesIndicateNonBook($categories));
    }

    /**
     * @return iterable<string, array{string|null, bool}>
     */
    public static function titles(): iterable
    {
        yield 'dvd' => ['Kalėdų pūga (DVD)', true];
        yield 'set' => ['Knygų komplektas', true];
        yield 'book' => ['Kalėdų pūga', false];
        yield 'empty' => ['', false];
        yield 'null' => [null, false];
    }

    #[DataProvider('titles')]
    public function testRecognisesNonBookTitles(?string $title, bool $nonBook): void
    {
        self::assertSame($nonBook, ValidationRules::titleIndicatesNonBook($title));
    }

    /**
     * @return iterable<string, array{string|null, string|null, bool}>
     */
    public static function aliases(): iterable
    {
        $canonical = 'https://shop.test/miško-knyga';

        yield 'different slug' => [$canonical, 'https://shop.test/kita-knyga', true];
        yield 'same url' => [$canonical, $canonical, false];
        yield 'same slug under a category' => [$canonical, 'https://shop.test/vaikams/miško-knyga', false];
        yield 'percent-encoded alias' => [$canonical, 'https://shop.test/mi%C5%A1ko-knyga', false];
        yield 'percent-encoded canonical' => ['https://shop.test/mi%C5%A1ko-knyga', $canonical, false];
        yield 'encoded trailing slash' => [$canonical, 'https://shop.test/miško-knyga%2F', false];
        yield 'alias with a query string' => [$canonical, $canonical . '?ref=a?b', false];
        yield 'canonical with a query string' => [$canonical . '?ref=a?b', $canonical, false];
        yield 'alias with a trailing slash' => [$canonical, $canonical . '/', false];
        yield 'canonical with a trailing slash' => [$canonical . '/', $canonical, false];
        yield 'html extension' => [$canonical . '.html', $canonical . '.htm', false];
        yield 'opencart route alias' => [$canonical, 'https://shop.test/index.php?route=product/product&product_id=12', false];
        yield 'opencart route canonical' => ['https://shop.test/index.php?route=product%2Fproduct&product_id=12', $canonical, false];
        yield 'id on one side only' => [$canonical . '-63594', $canonical, false];
        yield 'id on one side of different slugs' => ['https://shop.test/kita-63594', $canonical, true];
        yield 'empty canonical' => ['', $canonical, false];
        yield 'empty alias' => [$canonical, '', false];
        yield 'no canonical' => [null, $canonical, false];
        yield 'no alias' => [$canonical, null, false];
    }

    #[DataProvider('aliases')]
    public function testAnAliasIsGenuineOnlyWhenItNamesAnotherSlug(?string $canonical, ?string $alias, bool $genuine): void
    {
        self::assertSame($genuine, ValidationRules::isGenuineUrlAlias($canonical, $alias));
    }
}
