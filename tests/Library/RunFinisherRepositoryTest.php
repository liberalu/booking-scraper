<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Repositories\RunFinisherRepository;
use App\Support\Database;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class RunFinisherRepositoryTest extends TestCase
{
    private int $shopId;
    private RunFinisherRepository $finisher;

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();
        $this->finisher = new RunFinisherRepository();
        $this->shopId = DB::table('shops')->insertGetId([
            'name' => 'run-finisher-repository-test',
            'base_url' => 'https://finisher.test',
        ], 'id');
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    /**
     * @return iterable<string, array{string, ?string, ?string, ?string, list<string>}>
     */
    public static function endings(): iterable
    {
        yield 'completed' => ['completed', null, null, null, ['resolved']];
        yield 'completed with a reason' => ['completed', 'finished', 'finished', null, ['resolved']];
        yield 'failed with a reason' => ['failed', 'stall_timeout', 'stall_timeout', 'stall_timeout', ['new']];
        yield 'failed without a reason' => ['failed', null, null, 'finished_failed', ['new']];
    }

    /**
     * @param list<string> $failureStates
     */
    #[DataProvider('endings')]
    public function testEndingALiveRunClosesItsQueueAndRecordsTheOutcome(
        string $status,
        ?string $reason,
        ?string $closeReason,
        ?string $issueReason,
        array $failureStates,
    ): void {
        $runId = $this->makeRun('running', processed: 42, errors: 3);
        $itemId = $this->processingItem($runId);

        self::assertTrue($this->finisher->finish($runId, $status, $reason));

        self::assertSame(
            [
                'status' => $status,
                'close_reason' => $closeReason,
            ],
            (array) DB::table('scrape_runs')->where('id', $runId)->first(['status', 'close_reason']),
        );
        self::assertSame('failed', DB::table('scrape_url_items')->where('id', $itemId)->value('status'));
        self::assertSame($failureStates, $this->failureStates($runId));
        self::assertSame(
            $issueReason === null ? [] : [[
                'shop_id' => $this->shopId,
                'url' => "run:{$runId}",
                'field' => 'run',
                'raw_value' => $issueReason,
                'lifecycle_state' => 'new',
                'run_count' => 1,
            ]],
            $this->runFailedIssues($runId),
        );

        $events = DB::table('scrape_run_events')->where('run_id', $runId)->pluck('payload', 'event_type')->all();
        self::assertSame([$status], array_keys($events));
        self::assertIsString($events[$status]);
        self::assertJsonStringEqualsJsonString(
            json_encode([
                'close_reason' => $closeReason,
                'urls_processed' => 42,
                'error_count' => 3,
            ], JSON_THROW_ON_ERROR),
            $events[$status],
        );
    }

    public function testTheFirstCloseReasonIsKept(): void
    {
        $runId = $this->makeRun('running', closeReason: 'stall_timeout');

        $this->finisher->finish($runId, 'failed', 'heartbeat_timeout');

        self::assertSame('stall_timeout', DB::table('scrape_runs')->where('id', $runId)->value('close_reason'));
    }

    public function testAnAlreadyFinishedRunGetsNoSecondEventOrIssue(): void
    {
        $runId = $this->makeRun('failed');

        self::assertTrue($this->finisher->finish($runId, 'failed', 'late'));

        self::assertSame(0, DB::table('scrape_run_events')->where('run_id', $runId)->count());
        self::assertSame([], $this->runFailedIssues($runId));
    }

    public function testACrawlThatOutlivesTheReaperEndsAsCompleted(): void
    {
        $runId = $this->makeRun('running', processed: 7);
        $this->processingItem($runId);
        $this->finisher->finish($runId, 'failed', 'heartbeat_timeout');

        self::assertTrue($this->finisher->finish($runId, 'completed'));

        self::assertSame(
            [
                'status' => 'completed',
                'close_reason' => null,
            ],
            (array) DB::table('scrape_runs')->where('id', $runId)->first(['status', 'close_reason']),
        );
        self::assertSame(['resolved'], $this->failureStates($runId));
        self::assertSame(['resolved'], array_column($this->runFailedIssues($runId), 'lifecycle_state'));
        self::assertSame(
            ['failed', 'completed'],
            DB::table('scrape_run_events')->where('run_id', $runId)->orderBy('id')->pluck('event_type')->all(),
        );
    }

    public function testARestartedRunThatFailsAgainKeepsItsOneIssue(): void
    {
        $runId = $this->makeRun('running');
        $this->finisher->finish($runId, 'failed', 'stall_timeout');
        DB::table('scrape_runs')->where('id', $runId)->update([
            'status' => 'running',
        ]);

        self::assertTrue($this->finisher->finish($runId, 'failed', 'heartbeat_timeout'));

        self::assertSame(['stall_timeout'], array_column($this->runFailedIssues($runId), 'raw_value'));
    }

    public function testAnUnknownRunIsReportedAsNotFinished(): void
    {
        $runId = $this->makeRun('running');
        DB::table('scrape_runs')->where('id', $runId)->delete();

        self::assertFalse($this->finisher->finish($runId, 'completed'));
    }

    public function testAbortCountsOnlyTheItemsInProcessing(): void
    {
        $runId = $this->makeRun('running');
        self::assertSame(0, $this->finisher->abortProcessingItems($runId));

        $this->processingItem($runId, 'a');
        $this->processingItem($runId, 'b');

        self::assertSame(2, $this->finisher->abortProcessingItems($runId));
        self::assertSame(0, $this->finisher->abortProcessingItems($runId));
        self::assertSame(['new', 'new'], $this->failureStates($runId));
    }

    private function makeRun(
        string $status,
        int $processed = 0,
        int $errors = 0,
        ?string $closeReason = null,
    ): int {
        return DB::table('scrape_runs')->insertGetId([
            'shop_id' => $this->shopId,
            'phase' => 'scan',
            'status' => $status,
            'started_at' => Date::now('UTC'),
            'urls_processed' => $processed,
            'error_count' => $errors,
            'close_reason' => $closeReason,
        ], 'id');
    }

    private function processingItem(int $runId, string $slug = 'book'): int
    {
        return DB::table('scrape_url_items')->insertGetId([
            'run_id' => $runId,
            'shop_id' => $this->shopId,
            'url' => "https://finisher.test/{$slug}",
            'status' => 'processing',
            'created_at' => Date::now('UTC'),
        ], 'id');
    }

    /**
     * @return array<mixed>
     */
    private function failureStates(int $runId): array
    {
        return DB::table('scrape_failures')->where('run_id', $runId)->pluck('lifecycle_state')->all();
    }

    /**
     * @return list<array<mixed>>
     */
    private function runFailedIssues(int $runId): array
    {
        return array_values(DB::table('validation_issues')
            ->where('last_seen_run_id', $runId)
            ->where('issue', 'scrape_run_failed')
            ->get(['shop_id', 'url', 'field', 'raw_value', 'lifecycle_state', 'run_count'])
            ->map(static fn (object $row): array => (array) $row)
            ->all());
    }
}
