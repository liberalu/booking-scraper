<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\RunLauncher;
use App\Runs\RunLaunchRequest;
use App\Runs\ScanMode;
use ArrayObject;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Support\FixtureDatabase;
use Tests\Support\TestDatabase;
use Tests\Support\Typed;
use Tests\TestCase;
use Tests\UsesTestDatabase;

/**
 * What continuing, retrying and re-running a run does to it, and what a failed launch leaves behind.
 */
#[Group('db')]
final class RunSpawnTest extends TestCase
{
    use UsesTestDatabase;

    /**
     * Only a shop with a config file can be launched.
     */
    private const string SHOP = 'vaga';

    private int $shopId;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'dashboard.authentication_disabled' => true,
        ]);
        $this->useTestDatabase(FixtureDatabase::ensure(TestDatabase::dsn()));
        DB::beginTransaction();
        DB::table('shops')->insertOrIgnore([
            'name' => self::SHOP,
            'base_url' => 'https://vaga.lt',
        ]);
        $this->shopId = Typed::int(DB::table('shops')->where('name', self::SHOP)->value('id'));
        DB::table('scrape_runs')->where('shop_id', $this->shopId)->update([
            'status' => 'completed',
        ]);
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    public function testContinuingReopensTheRunAndLaunchesIt(): void
    {
        $launches = $this->launcher();
        $runId = $this->createRun();
        $this->item($runId, 'pending');
        $retryable = $this->item($runId, 'failed', 'run_aborted');
        $permanent = $this->item($runId, 'failed', 'http_404', 404);

        $this->postJson("/api/runs/{$runId}/continue")->assertOk()->assertExactJson([
            'status' => 'continued',
            'run_id' => $runId,
            'shop' => self::SHOP,
        ]);

        $this->assertRun($runId, 'running', null, null);
        self::assertSame('pending', $this->itemStatus($retryable));
        self::assertSame('failed', $this->itemStatus($permanent));
        self::assertSame([
            'pending_count' => 1,
        ], $this->event($runId, 'continued'));
        self::assertSame([['scan', self::SHOP, '', $runId]], $launches->getArrayCopy());
    }

    public function testAFailedLaunchPutsAContinuedRunBack(): void
    {
        $this->launcher(works: false);
        $runId = $this->createRun();
        $this->item($runId, 'pending');

        $this->postJson("/api/runs/{$runId}/continue")->assertStatus(503);

        $this->assertRun($runId, 'failed', 'stall_timeout', 123);
    }

    public function testARunThatEndsBeforeItIsLockedIsNotContinued(): void
    {
        $launches = $this->launcher();
        $runId = $this->createRun();
        $this->item($runId, 'pending');
        $this->beforeTheLock('"phase" not in', static fn (): int => DB::table('scrape_runs')->where('id', $runId)->update([
            'status' => 'completed',
        ]));

        $this->postJson("/api/runs/{$runId}/continue")->assertStatus(400)
            ->assertJsonPath('detail', "Only failed runs can be continued; status='completed'");

        $this->assertRun($runId, 'completed', 'stall_timeout', 123);
        self::assertCount(0, $launches);
    }

    public function testRetryingAFinishedRunRequeuesTheMatchingUrlsAndLaunchesIt(): void
    {
        $launches = $this->launcher();
        $runId = $this->createRun([
            'status' => 'completed',
        ]);
        $matching = $this->item($runId, 'failed', 'http_404', 404);
        $other = $this->item($runId, 'failed', 'request_error');

        $this->postJson("/api/runs/{$runId}/retry?error_reason=http_404&http_status=404")->assertOk()->assertExactJson([
            'retried' => 1,
            'run_id' => $runId,
            'run_status' => 'running',
            'spawned' => true,
        ]);

        $this->assertRun($runId, 'running', null, null);
        self::assertSame('pending', $this->itemStatus($matching));
        self::assertSame(0, DB::table('scrape_url_items')->where('id', $matching)->value('attempts'));
        self::assertSame('failed', $this->itemStatus($other));
        self::assertEquals([
            'error_reason_filter' => 'http_404',
            'http_status_filter' => 404,
            'rows_reset' => 1,
        ], $this->event($runId, 'retry_failures'));
        self::assertSame([['scan', self::SHOP, '', $runId]], $launches->getArrayCopy());
    }

    public function testRetryingARunningRunOnlyRequeues(): void
    {
        $launches = $this->launcher();
        $runId = $this->createRun([
            'status' => 'running',
        ]);
        $item = $this->item($runId, 'failed', 'request_error');

        $this->postJson("/api/runs/{$runId}/retry")->assertOk()->assertExactJson([
            'retried' => 1,
            'run_id' => $runId,
            'run_status' => 'running',
            'spawned' => false,
        ]);

        $this->assertRun($runId, 'running', 'stall_timeout', 123);
        self::assertSame('pending', $this->itemStatus($item));
        self::assertCount(0, $launches);
    }

    public function testARunThatEndsBeforeItIsLockedIsLaunchedToRetryItsUrls(): void
    {
        $launches = $this->launcher();
        $runId = $this->createRun([
            'status' => 'running',
        ]);
        $this->item($runId, 'failed', 'request_error');
        $this->beforeTheLock('select exists', static fn (): int => DB::table('scrape_runs')->where('id', $runId)->update([
            'status' => 'completed',
        ]));

        $this->postJson("/api/runs/{$runId}/retry")->assertOk()->assertJsonPath('spawned', true);

        $this->assertRun($runId, 'running', null, null);
        self::assertSame([['scan', self::SHOP, '', $runId]], $launches->getArrayCopy());
    }

    public function testAFailedLaunchPutsARetriedRunBack(): void
    {
        $this->launcher(works: false);
        $runId = $this->createRun();
        $this->item($runId, 'failed', 'request_error');

        $this->postJson("/api/runs/{$runId}/retry")->assertStatus(503);

        $this->assertRun($runId, 'failed', 'stall_timeout', 123);
    }

    public function testRerunningAFailedScanAdoptsWhatItLeftPending(): void
    {
        $launches = $this->launcher();
        $withQueue = $this->createRun();
        $this->item($withQueue, 'pending');
        $discover = $this->createRun([
            'phase' => 'discover_sitemap',
        ]);

        $this->postJson("/api/runs/{$withQueue}/rerun")->assertOk();
        $this->postJson("/api/runs/{$discover}/rerun")->assertOk();

        self::assertSame([
            ['scan', self::SHOP, '', $withQueue],
            ['discover', self::SHOP, 'sitemap', null],
        ], $launches->getArrayCopy());
        self::assertTrue(DB::table('scrape_runs')->where('id', $withQueue)->value('resumable_after_failure'));
        self::assertFalse(DB::table('scrape_runs')->where('id', $discover)->value('resumable_after_failure'));
        self::assertSame([
            'previous_status' => 'failed',
        ], $this->event($discover, 'rerun'));
    }

    /**
     * @return ArrayObject<int, array{string, string, string, int|null}> phase, shop, strategy and adopted run of each launch
     */
    private function launcher(bool $works = true): ArrayObject
    {
        /** @var ArrayObject<int, array{string, string, string, int|null}> $launches */
        $launches = new ArrayObject();
        $this->app->instance(RunLauncher::class, new readonly class($launches, $works) implements RunLauncher {
            /**
             * @param ArrayObject<int, array{string, string, string, int|null}> $launches
             */
            public function __construct(
                private ArrayObject $launches,
                private bool $works,
            ) {
            }

            public function spawn(
                string $phase,
                string $shop,
                string $strategy = '',
                ScanMode $mode = ScanMode::Delta,
                string $urls = '',
                ?int $cronJobId = null,
                string $role = 'operator',
                ?int $adoptRunId = null,
            ): array {
                if (!$this->works) {
                    throw new RuntimeException('not writable');
                }
                $this->launches->append([$phase, $shop, $strategy, $adoptRunId]);

                return [
                    'log' => '',
                    'pid' => 1,
                    'cmd' => [],
                ];
            }

            public function spawnRequest(RunLaunchRequest $request): array
            {
                throw new RuntimeException('not expected');
            }
        });

        return $launches;
    }

    /**
     * Runs $change once, right after the check that sends a query containing $check.
     */
    private function beforeTheLock(string $check, callable $change): void
    {
        $done = false;
        DB::listen(static function (QueryExecuted $query) use ($check, $change, &$done): void {
            if (!$done && str_contains($query->sql, $check)) {
                $done = true;
                $change();
            }
        });
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createRun(array $values = []): int
    {
        return DB::table('scrape_runs')->insertGetId([
            'shop_id' => $this->shopId,
            'phase' => 'scan',
            'status' => 'failed',
            'close_reason' => 'stall_timeout',
            'pid' => 123,
            'urls_processed' => 0,
            'started_at' => '2026-01-01 00:00:00+00',
            'finished_at' => '2026-01-01 01:00:00+00',
            'last_heartbeat' => '2026-01-01 00:59:00+00',
            ...$values,
        ]);
    }

    private function item(int $runId, string $status, ?string $errorReason = null, ?int $httpStatus = null): int
    {
        $url = 'https://vaga.lt/' . uniqid();
        $itemId = DB::table('scrape_url_items')->insertGetId([
            'run_id' => $runId,
            'shop_id' => $this->shopId,
            'url' => $url,
            'status' => $status,
            'attempts' => $errorReason === null ? 0 : 1,
            'created_at' => now(),
        ]);
        if ($errorReason !== null) {
            DB::table('scrape_failures')->insert([
                'scrape_url_item_id' => $itemId,
                'run_id' => $runId,
                'shop_id' => $this->shopId,
                'url' => $url,
                'error_reason' => $errorReason,
                'http_status' => $httpStatus,
            ]);
        }

        return $itemId;
    }

    private function itemStatus(int $itemId): string
    {
        return Typed::string(DB::table('scrape_url_items')->where('id', $itemId)->value('status'));
    }

    private function assertRun(int $runId, string $status, ?string $closeReason, ?int $pid): void
    {
        $run = Typed::array((array) DB::table('scrape_runs')->where('id', $runId)->first());
        self::assertSame($status, $run['status']);
        self::assertSame($closeReason, $run['close_reason']);
        self::assertSame($pid, $run['pid']);
        self::assertSame($closeReason === null, $run['finished_at'] === null);
    }

    /**
     * @return array<mixed>
     */
    private function event(int $runId, string $type): array
    {
        $payload = DB::table('scrape_run_events')->where('run_id', $runId)->where('event_type', $type)->value('payload');

        return Typed::array(json_decode(Typed::string($payload), true));
    }
}
