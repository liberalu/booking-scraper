<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Crawler\IssueBuffer;
use App\Issues\CrawlerIssueType;
use App\Models\Shop;
use App\Support\Database;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;
use Tests\Support\StderrCapture;
use Tests\Support\TestDatabase;

final class IssueBufferTest extends TestCase
{
    private const string URL = 'https://issue-buffer.test/book';

    private int $shopId;
    private int $runId;

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();
        $this->shopId = Shop::firstOrCreate([
            'name' => 'issue-buffer-test',
        ], [
            'base_url' => 'https://issue-buffer.test',
        ])->id;
        $this->runId = DB::table('scrape_runs')->insertGetId([
            'shop_id' => $this->shopId,
            'phase' => 'scan',
            'status' => 'running',
            'started_at' => Date::now('UTC'),
            'urls_processed' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    public function testAnIssueIsReportedOnStderrAsItIsFound(): void
    {
        $written = StderrCapture::during(static function (): void {
            (new IssueBuffer())->add(CrawlerIssueType::InvalidPrice, 'price', self::URL, 'n/a');
        });

        self::assertSame(
            "  validation [invalid_price] field=price url=https://issue-buffer.test/book n/a\n",
            $written,
        );
    }

    public function testDrainHandsTheIssuesOverOnce(): void
    {
        $issues = $this->bufferWithTwoIssues();

        self::assertSame(2, $issues->count());
        self::assertSame([
            [
                'url' => self::URL,
                'field' => 'price',
                'issue' => 'invalid_price',
                'raw_value' => 'n/a',
            ],
            [
                'url' => self::URL,
                'field' => 'title',
                'issue' => 'missing_title',
                'raw_value' => null,
            ],
        ], $issues->drain());
        self::assertSame(0, $issues->count());
        self::assertSame([], $issues->drain());
    }

    public function testResetForgetsTheIssues(): void
    {
        $issues = $this->bufferWithTwoIssues();

        $issues->reset();

        self::assertSame([], $issues->drain());
    }

    public function testFlushWritesTheIssuesOnce(): void
    {
        $issues = $this->bufferWithTwoIssues();

        self::assertSame(2, $issues->flush($this->shopId, $this->runId));
        self::assertSame(0, $issues->flush($this->shopId, $this->runId));

        $rows = DB::table('validation_issues')
            ->where('shop_id', $this->shopId)
            ->orderBy('issue')
            ->get(['url', 'field', 'issue', 'raw_value', 'first_seen_run_id', 'last_seen_run_id', 'run_count'])
            ->map(static fn (object $row): array => (array) $row)
            ->all();

        self::assertSame([
            [
                'url' => self::URL,
                'field' => 'price',
                'issue' => 'invalid_price',
                'raw_value' => 'n/a',
                'first_seen_run_id' => $this->runId,
                'last_seen_run_id' => $this->runId,
                'run_count' => 1,
            ],
            [
                'url' => self::URL,
                'field' => 'title',
                'issue' => 'missing_title',
                'raw_value' => null,
                'first_seen_run_id' => $this->runId,
                'last_seen_run_id' => $this->runId,
                'run_count' => 1,
            ],
        ], $rows);
    }

    public function testAFailedWriteIsReportedAndDoesNotStopTheCrawl(): void
    {
        $issues = $this->bufferWithTwoIssues();
        $flushed = null;

        $written = StderrCapture::during(function () use ($issues, &$flushed): void {
            $flushed = $issues->flush($this->shopId, -1);
        });

        self::assertSame(0, $flushed);
        self::assertStringStartsWith('  could not write validation issues: SQLSTATE[23503]', $written);
        self::assertStringEndsWith("\n", $written);
    }

    private function bufferWithTwoIssues(): IssueBuffer
    {
        $issues = new IssueBuffer();
        StderrCapture::during(static function () use ($issues): void {
            $issues->add(CrawlerIssueType::InvalidPrice, 'price', self::URL, 'n/a');
            $issues->add(CrawlerIssueType::MissingTitle, 'title', self::URL);
        });

        return $issues;
    }
}
