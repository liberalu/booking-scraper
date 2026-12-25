<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FixtureDatabase;
use Tests\Support\TestDatabase;
use Tests\Support\Typed;
use Tests\TestCase;
use Tests\UsesTestDatabase;

#[Group('db')]
final class RunDetailTest extends TestCase
{
    use UsesTestDatabase;

    private int $shopId;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'dashboard.authentication_disabled' => true,
        ]);
        $this->useTestDatabase(FixtureDatabase::ensure(TestDatabase::dsn()));
        DB::beginTransaction();
        $this->shopId = Typed::int(DB::table('shops')->where('name', 'synthetic')->value('id'));
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    #[DataProvider('closeReasons')]
    public function testTheCloseReasonSaysHowTheRunEnded(
        string $status,
        int $errors,
        ?string $stored,
        ?string $issueReason,
        ?string $expected,
    ): void {
        $runId = $this->createRun([
            'status' => $status,
            'error_count' => $errors,
            'close_reason' => $stored,
        ]);
        if ($issueReason !== null) {
            $this->issue($runId, 'run', 'scrape_run_failed', $issueReason);
        }

        $this->getJson("/api/runs/{$runId}")->assertOk()->assertJsonPath('close_reason', $expected);
    }

    /**
     * @return iterable<string, array{string, int, ?string, ?string, ?string}>
     */
    public static function closeReasons(): iterable
    {
        yield 'completed' => ['completed', 0, 'finished', null, 'completed_ok'];
        yield 'completed with errors' => ['completed', 2, 'finished', null, 'completed_with_errors'];
        yield 'still running' => ['running', 0, 'stopped', null, null];
        yield 'failed with a reason' => ['failed', 0, 'stall_timeout', 'older reason', 'stall_timeout'];
        yield 'failed, reason only in the issue' => ['failed', 0, null, 'killed', 'killed'];
        yield 'failed, both reasons empty' => ['failed', 0, '', '', 'failed'];
        yield 'failed without any reason' => ['failed', 0, null, null, 'failed'];
    }

    public function testTheDetailCountsWhatTheRunLeftBehind(): void
    {
        $runId = $this->createRun([
            'phase' => 'scan',
            'status' => 'running',
            'urls_total' => 4,
            'items_added' => 90,
            'items_updated' => 90,
        ]);
        $this->book('Added', $runId);
        $changed = $this->book('Changed');
        $this->change($changed, $runId, 'title');
        $this->change($changed, $runId, 'price');
        foreach (['pending', 'pending', 'done', 'failed'] as $index => $status) {
            DB::table('scrape_url_items')->insert([
                'run_id' => $runId,
                'shop_id' => $this->shopId,
                'url' => "https://run-detail.test/{$index}",
                'status' => $status,
                'created_at' => '2026-01-01 00:00:00+00',
            ]);
        }
        $this->issue($runId, 'isbn', 'rare');
        $this->issue($runId, 'price', 'common');
        $this->issue($runId, 'price', 'common');
        foreach ([
            ['paused', '2026-01-02 10:00:00.250000+00', 'operator', null],
            ['started', '2026-01-01 10:00:00+00', null, '{"rescrape": true, "nested": {"n": 1}}'],
        ] as [$type, $at, $actor, $payload]) {
            DB::table('scrape_run_events')->insert([
                'run_id' => $runId,
                'event_type' => $type,
                'created_at' => $at,
                'actor' => $actor,
                'payload' => $payload,
            ]);
        }

        $detail = Typed::map($this->getJson("/api/runs/{$runId}")->assertOk()->json());

        self::assertSame([1, 1, 2], [$detail['items_added'], $detail['items_updated'], $detail['items']]);
        self::assertSame(2, $detail['pending_count']);
        self::assertSame(50, $detail['progress']);
        self::assertSame('full', $detail['phase_mode']);
        self::assertSame([
            [
                'field' => 'price',
                'issue' => 'common',
                'count' => 2,
            ],
            [
                'field' => 'isbn',
                'issue' => 'rare',
                'count' => 1,
            ],
        ], $detail['issues']);
        $events = array_map(Typed::map(...), Typed::array($detail['events']));
        self::assertSame(['id', 'event_type', 'created_at', 'actor', 'payload'], array_keys($events[0]));
        self::assertSame(['started', 'paused'], array_column($events, 'event_type'));
        self::assertSame(
            ['2026-01-01T10:00:00+00:00', '2026-01-02T10:00:00.250000+00:00'],
            array_column($events, 'created_at'),
        );
        self::assertSame([null, 'operator'], array_column($events, 'actor'));
        self::assertSame([
            [
                'nested' => [
                    'n' => 1,
                ],
                'rescrape' => true,
            ],
            null,
        ], array_column($events, 'payload'));
    }

    public function testAddedBooksAreListedByTitleAndPaged(): void
    {
        $runId = $this->createRun();
        foreach (['Cee', 'Aaa', 'Bee'] as $title) {
            $this->book($title, $runId);
        }

        $first = $this->getJson("/api/runs/{$runId}/books?per_page=2")->assertOk();
        self::assertSame(['Aaa', 'Bee'], array_column(Typed::array($first->json('books')), 'title'));
        $first->assertJsonPath('total', 3)->assertJsonPath('page', 1)->assertJsonPath('pages', 2)
            ->assertJsonPath('books.0.shop', 'synthetic')
            ->assertJsonMissingPath('books.0.changed_fields');

        $second = $this->getJson("/api/runs/{$runId}/books?per_page=2&page=2&type=added")->assertOk();
        self::assertSame(['Cee'], array_column(Typed::array($second->json('books')), 'title'));
        $second->assertJsonPath('total', 3)->assertJsonPath('page', 2)->assertJsonPath('pages', 2);
    }

    public function testUpdatedBooksNameTheFieldsThisRunChanged(): void
    {
        $runId = $this->createRun();
        $otherRunId = $this->createRun();
        $second = $this->book('Bee');
        $first = $this->book('Aaa');
        $this->change($second, $runId, 'price');
        foreach (['title', 'price', 'price', 'is_active', 'isbn'] as $field) {
            $this->change($first, $runId, $field);
        }
        $this->change($first, $otherRunId, 'publisher');
        $this->change($this->book('Elsewhere'), $otherRunId, 'publisher');

        $response = $this->getJson("/api/runs/{$runId}/books?type=updated")->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('pages', 1);

        self::assertSame([
            'Aaa' => 'is_active, isbn, price, title',
            'Bee' => 'price',
        ], array_column(Typed::array($response->json('books')), 'changed_fields', 'title'));
    }

    public function testAnUnknownBookListIsRejected(): void
    {
        $this->getJson("/api/runs/{$this->createRun()}/books?type=deleted")
            ->assertBadRequest()
            ->assertExactJson([
                'detail' => "type must be 'added' or 'updated'",
            ]);
    }

    /**
     * @param array<string, int|string|null> $values
     */
    private function createRun(array $values = []): int
    {
        return DB::table('scrape_runs')->insertGetId([
            'shop_id' => $this->shopId,
            'phase' => 'scan',
            'status' => 'completed',
            'urls_processed' => 0,
            'started_at' => '2026-01-01 00:00:00+00',
            ...$values,
        ]);
    }

    private function book(string $title, ?int $createdRunId = null): int
    {
        return DB::table('shop_books')->insertGetId([
            'shop_id' => $this->shopId,
            'url' => 'https://run-detail.test/' . $title,
            'title' => $title,
            'type' => 'book',
            'in_stock' => true,
            'is_active' => true,
            'match_status' => 'unmatched',
            'created_run_id' => $createdRunId,
            'first_seen_at' => '2026-01-01 00:00:00+00',
            'last_seen_at' => '2026-01-01 00:00:00+00',
        ]);
    }

    private function change(int $bookId, int $runId, string $field): void
    {
        DB::table('shop_book_changes')->insert([
            'shop_book_id' => $bookId,
            'scrape_run_id' => $runId,
            'field' => $field,
            'changed_at' => '2026-01-01 00:00:00+00',
        ]);
    }

    private function issue(int $runId, string $field, string $issue, ?string $rawValue = null): void
    {
        DB::table('validation_issues')->insert([
            'last_seen_run_id' => $runId,
            'shop_id' => $this->shopId,
            'url' => 'https://run-detail.test/issue-' . DB::table('validation_issues')->count(),
            'field' => $field,
            'issue' => $issue,
            'raw_value' => $rawValue,
        ]);
    }
}
