<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FixtureDatabase;
use Tests\Support\TestDatabase;
use Tests\TestCase;
use Tests\UsesTestDatabase;

final class BookLanguageFilterTest extends TestCase
{
    use UsesTestDatabase;

    private const string TITLE = 'Kalbų filtro knyga';

    private static ?string $dsn = null;

    protected function setUp(): void
    {
        parent::setUp();
        self::$dsn ??= FixtureDatabase::ensure(
            TestDatabase::dsn(),
            recreate: true,
        );
        $this->useTestDatabase(self::$dsn);
        config([
            'dashboard.authentication_disabled' => true,
        ]);
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    #[Group('db')]
    public function testBooksAreFilteredByAnyOfTheirLanguages(): void
    {
        $bilingual = $this->book('{testinė-a,testinė-b}');
        $single = $this->book('{testinė-b}');
        $unknown = $this->book(null);

        $this->assertListed([$bilingual], [
            'language' => 'testinė-a',
        ]);
        $this->assertListed([$single, $bilingual], [
            'language' => 'testinė-b',
        ]);
        $this->assertListed([$unknown], [
            'has_language' => 'false',
        ]);
        $this->assertListed([$single, $bilingual], [
            'has_language' => 'true',
        ]);
        $this->assertListed([$unknown, $single, $bilingual], []);

        $languages = $this->getJson('/api/books/languages')->assertOk()->json();
        self::assertIsArray($languages);
        self::assertContains('testinė-a', $languages);
        self::assertLessThan(
            array_search('testinė-a', $languages, true),
            array_search('testinė-b', $languages, true),
        );
    }

    private function book(?string $languages): int
    {
        return DB::table('books')->insertGetId([
            'title' => self::TITLE,
            'data_source' => 'shop_inferred',
            'languages' => $languages,
        ]);
    }

    /**
     * @param list<int> $ids
     * @param array<string, string> $filter
     */
    private function assertListed(array $ids, array $filter): void
    {
        $this->getJson('/api/books?' . http_build_query($filter + [
            'search' => self::TITLE,
        ]))
            ->assertOk()
            ->assertJsonPath('books.*.id', $ids);
    }
}
