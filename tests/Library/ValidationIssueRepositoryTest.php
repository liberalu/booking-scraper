<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Repositories\ValidationIssueRepository;
use App\Support\Database;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class ValidationIssueRepositoryTest extends TestCase
{
    private const string BASE = 'https://issues.test';

    private int $shopId;
    private int $firstRun;
    private int $secondRun;
    private ValidationIssueRepository $issues;

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();
        $this->issues = new ValidationIssueRepository(Database::manager());
        $this->shopId = DB::table('shops')->insertGetId([
            'name' => 'validation-issue-repository-test',
            'base_url' => self::BASE,
        ], 'id');
        $this->firstRun = $this->makeRun();
        $this->secondRun = $this->makeRun();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    public function testAnIssueIsAttachedToWhateverItsUrlBelongsTo(): void
    {
        $bookId = $this->makeBook('/book');
        $otherId = $this->makeBook('/other');
        $urlId = $this->makeDiscoveredUrl('/found');

        $this->issues->upsert([
            $this->issue('/book'),
            $this->issue('/found/?utm_source=mail'),
            $this->issue('/nowhere'),
            $this->issue(''),
            [
                ...$this->issue('/named-by-the-caller'),
                'shop_book_id' => $otherId,
            ],
        ], $this->shopId, $this->firstRun);

        self::assertSame(
            [
                ['/book', $bookId, null],
                ['/found/?utm_source=mail', null, $urlId],
                ['/named-by-the-caller', $otherId, null],
                ['/nowhere', null, null],
                ['', null, null],
            ],
            $this->attachments(),
        );
    }

    public function testAnAttachedIssueDoesNotTakeTheDiscoveredUrlFromAnUnattachedOne(): void
    {
        $bookId = $this->makeBook('/canonical');
        $urlId = $this->makeDiscoveredUrl('/found');

        $this->issues->upsert([
            $this->issue('/found'),
            [
                ...$this->issue('/found/'),
                'shop_book_id' => $bookId,
            ],
        ], $this->shopId, $this->firstRun);

        self::assertSame(
            [
                ['/found', null, $urlId],
                ['/found/', $bookId, null],
            ],
            $this->attachments(),
        );
    }

    public function testAnAttachedIssueKeepsItsEntityWhenItsUrlIsAlsoABook(): void
    {
        $bookId = $this->makeBook('/book');
        $urlId = $this->makeDiscoveredUrl('/book');

        $this->issues->upsert([
            [
                ...$this->issue('/book'),
                'discovered_url_id' => $urlId,
            ],
            $this->issue('/book'),
        ], $this->shopId, $this->firstRun);

        self::assertEqualsCanonicalizing(
            [['/book', null, $urlId], ['/book', $bookId, null]],
            $this->attachments(),
        );
    }

    public function testAnotherShopsRowsAreNotAttached(): void
    {
        $otherShop = DB::table('shops')->insertGetId([
            'name' => 'validation-issue-repository-other',
            'base_url' => self::BASE,
        ], 'id');
        $this->makeBook('/book', $otherShop);
        $this->makeDiscoveredUrl('/found', $otherShop);

        $this->issues->upsert([$this->issue('/book'), $this->issue('/found')], $this->shopId, $this->firstRun);

        self::assertSame([['/book', null, null], ['/found', null, null]], $this->attachments());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function entities(): iterable
    {
        yield 'shop book' => ['/book'];
        yield 'discovered url' => ['/found'];
        yield 'bare url' => ['/nowhere'];
    }

    public function testTheSameIssueOnTwoDiscoveredUrlsIsStoredForEach(): void
    {
        $first = $this->makeDiscoveredUrl('/found');
        $second = $this->makeDiscoveredUrl('/found-too');

        $this->issues->upsert([$this->issue('/found'), $this->issue('/found-too')], $this->shopId, $this->firstRun);

        self::assertSame([['/found', null, $first], ['/found-too', null, $second]], $this->attachments());
    }

    public function testBothSpellingsOfADiscoveredUrlAreAttached(): void
    {
        $urlId = $this->makeDiscoveredUrl('/found');

        $this->issues->upsert([
            $this->issue('/found'),
            [
                ...$this->issue('/found/'),
                'field' => 'author',
            ],
        ], $this->shopId, $this->firstRun);

        self::assertSame([['/found', null, $urlId], ['/found/', null, $urlId]], $this->attachments());
    }

    #[DataProvider('entities')]
    public function testAnIssueRepeatedWithinOneRunIsStoredOnceWithItsLastValue(string $path): void
    {
        $this->makeBook('/book');
        $this->makeDiscoveredUrl('/found');

        $this->issues->upsert([
            [
                ...$this->issue($path),
                'raw_value' => 'first',
            ],
            [
                ...$this->issue($path),
                'raw_value' => 'last',
            ],
            [
                ...$this->issue($path),
                'field' => 'another-field',
                'raw_value' => 'kept apart by field',
            ],
            [
                ...$this->issue($path),
                'issue' => 'another_issue',
                'raw_value' => 'kept apart by issue',
            ],
        ], $this->shopId, $this->firstRun);

        self::assertEqualsCanonicalizing(
            ['last', 'kept apart by field', 'kept apart by issue'],
            DB::table('validation_issues')->where('shop_id', $this->shopId)->pluck('raw_value')->all(),
        );
        self::assertSame([1], DB::table('validation_issues')->where('shop_id', $this->shopId)->distinct()->pluck('run_count')->all());
    }

    #[DataProvider('entities')]
    public function testSeeingAnIssueAgainUpdatesItsOneRow(string $path): void
    {
        $this->makeBook('/book');
        $this->makeDiscoveredUrl('/found');

        $this->issues->upsert([$this->issue($path, 'old')], $this->shopId, $this->firstRun);
        $this->issues->upsert([$this->issue($path, 'new')], $this->shopId, $this->secondRun);

        self::assertEquals(
            [(object) [
                'first_seen_run_id' => $this->firstRun,
                'last_seen_run_id' => $this->secondRun,
                'raw_value' => 'new',
                'run_count' => 2,
                'lifecycle_state' => 'new',
            ]],
            DB::table('validation_issues')->where('shop_id', $this->shopId)
                ->get(['first_seen_run_id', 'last_seen_run_id', 'raw_value', 'run_count', 'lifecycle_state'])
                ->all(),
        );
    }

    public function testAnEmptyBatchWritesNothing(): void
    {
        $this->issues->upsert([], $this->shopId, $this->firstRun);

        self::assertSame([], $this->attachments());
    }

    public function testOpenIssuesTheRunDidNotSeeAreResolved(): void
    {
        $this->issues->upsert([$this->issue('/gone'), $this->issue('/still')], $this->shopId, $this->firstRun);
        $this->issues->upsert([$this->issue('/still')], $this->shopId, $this->secondRun);

        self::assertSame(1, $this->issues->resolveGone($this->shopId, $this->secondRun));
        self::assertSame(0, $this->issues->resolveGone($this->shopId, $this->secondRun));

        $states = DB::table('validation_issues')->where('shop_id', $this->shopId)->pluck('lifecycle_state', 'url');
        self::assertSame('resolved', $states[self::BASE . '/gone']);
        self::assertSame('new', $states[self::BASE . '/still']);
        self::assertSame(
            [self::BASE . '/gone'],
            DB::table('validation_issues')->where('shop_id', $this->shopId)->whereNotNull('resolved_at')->pluck('url')->all(),
        );
    }

    /**
     * @return array{url: string, field: string, issue: string, raw_value: string}
     */
    private function issue(string $path, string $rawValue = 'raw'): array
    {
        return [
            'url' => $path === '' ? '' : self::BASE . $path,
            'field' => 'title',
            'issue' => 'missing',
            'raw_value' => $rawValue,
        ];
    }

    /**
     * @return list<array{string, mixed, mixed}>
     */
    private function attachments(): array
    {
        $found = [];
        foreach (DB::table('validation_issues')->where('shop_id', $this->shopId)->get() as $row) {
            self::assertIsString($row->url);
            $found[] = [str_replace(self::BASE, '', $row->url), $row->shop_book_id, $row->discovered_url_id];
        }
        usort($found, static fn (array $a, array $b): int => [$a[0] === '', $a[0]] <=> [$b[0] === '', $b[0]]);

        return $found;
    }

    private function makeRun(): int
    {
        return DB::table('scrape_runs')->insertGetId([
            'shop_id' => $this->shopId,
            'phase' => 'validate',
            'status' => 'running',
            'started_at' => Date::now('UTC'),
            'urls_processed' => 0,
        ], 'id');
    }

    private function makeBook(string $path, ?int $shopId = null): int
    {
        return DB::table('shop_books')->insertGetId([
            'shop_id' => $shopId ?? $this->shopId,
            'url' => self::BASE . $path,
            'title' => 'Knyga',
            'match_status' => 'unmatched',
            'is_active' => true,
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
        ], 'id');
    }

    private function makeDiscoveredUrl(string $path, ?int $shopId = null): int
    {
        return DB::table('discovered_urls')->insertGetId([
            'shop_id' => $shopId ?? $this->shopId,
            'url' => self::BASE . $path,
            'normalized_url' => self::BASE . $path,
            'source' => 'sitemap',
            'fail_count' => 0,
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
        ], 'id');
    }
}
