<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Repositories\RunFinisherRepository;
use App\Support\Database;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class RunFinisherMechanicsTest extends TestCase
{
    private static bool $booted = false;
    private int $shopId;

    protected function setUp(): void
    {
        if (!self::$booted) {
            Database::boot(TestDatabase::dsn());
            self::$booted = true;
        }
        DB::beginTransaction();
        $this->shopId = DB::table('shops')->insertGetId(
            [
                'name' => 'finisher-test',
                'base_url' => 'https://finisher.test',
            ],
            'id',
        );
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    /**
     * run_aborted / stuck_in_processing describe how a run stopped, and the
     * replacement process re-queues them. Once the run completes they are
     * history; an http_404 is about the URL and stays until the URL is decided.
     */
    public function testCompletingARunResolvesItsRetryMechanicsFailuresOnly(): void
    {
        $runId = DB::table('scrape_runs')->insertGetId([
            'shop_id' => $this->shopId,
            'phase' => 'scan',
            'status' => 'running',
            'started_at' => Date::now('UTC'),
            'urls_processed' => 0,
            'items_added' => 0,
            'items_updated' => 0,
            'errors_4xx' => 0,
            'errors_5xx' => 0,
            'error_count' => 0,
        ], 'id');
        $aborted = $this->failure($runId, 'https://finisher.test/a', 'run_aborted');
        $stuck = $this->failure($runId, 'https://finisher.test/b', 'stuck_in_processing');
        $gone = $this->failure($runId, 'https://finisher.test/c', 'http_404');

        (new RunFinisherRepository())->finish($runId, 'completed');

        self::assertSame('resolved', DB::table('scrape_failures')->where('id', $aborted)->value('lifecycle_state'));
        self::assertSame('resolved', DB::table('scrape_failures')->where('id', $stuck)->value('lifecycle_state'));
        self::assertSame('new', DB::table('scrape_failures')->where('id', $gone)->value('lifecycle_state'));
    }

    private function failure(int $runId, string $url, string $reason): int
    {
        $itemId = DB::table('scrape_url_items')->insertGetId([
            'run_id' => $runId,
            'shop_id' => $this->shopId,
            'url' => $url,
            'status' => 'failed',
            'created_at' => Date::now('UTC'),
        ], 'id');

        return DB::table('scrape_failures')->insertGetId([
            'scrape_url_item_id' => $itemId,
            'run_id' => $runId,
            'shop_id' => $this->shopId,
            'url' => $url,
            'error_reason' => $reason,
            'lifecycle_state' => 'new',
        ], 'id');
    }
}
