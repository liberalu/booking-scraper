<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Support\Database;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\TestDatabase;
use Tests\Support\Typed;

/**
 * Interrupts a real `bin/crawl scan` and resumes it, against a fake FlareSolverr.
 */
final class ScanResumeEndToEndTest extends TestCase
{
    /**
     * More than bin/crawl's default --max-urls, which once capped every resume.
     */
    private const int URLS = 30;

    private int $shopId;
    private bool $createdShop = false;
    private int $lastRunId;
    private string $hits;
    private Process $flare;
    private int $port;

    protected function setUp(): void
    {
        Database::boot($this->dsn());
        $existing = DB::table('shops')->where('name', 'humanitas')->value('id');
        $this->createdShop = $existing === null;
        $this->shopId = Typed::int($existing ?? DB::table('shops')->insertGetId(
            [
                'name' => 'humanitas',
                'base_url' => 'https://www.humanitas.lt',
            ],
            'id',
        ));
        DB::table('shop_settings')->insert([
            'shop_id' => $this->shopId,
            'key' => 'download_delay',
            'value' => '0',
            'type' => 'float',
        ]);
        $this->lastRunId = Typed::int(DB::table('scrape_runs')->max('id') ?? 0);

        $this->hits = (string) tempnam(sys_get_temp_dir(), 'flare-hits-');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $this->flare = new Process(
            [PHP_BINARY, '-S', "127.0.0.1:{$this->port}", __DIR__ . '/../Support/fake-flaresolverr.php'],
            env: [
                'FAKE_FLARE_LOG' => $this->hits,
            ],
        );
        $this->flare->start();
        $this->waitUntil(fn (): bool => @fsockopen('127.0.0.1', $this->port) !== false, 'fake FlareSolverr');
    }

    protected function tearDown(): void
    {
        $this->flare->stop();
        @unlink($this->hits);
        $runs = DB::table('scrape_runs')->where('shop_id', $this->shopId)->where('id', '>', $this->lastRunId)->pluck('id');
        DB::table('validation_issues')->whereIn('last_seen_run_id', $runs)->delete();
        DB::table('scrape_failures')->whereIn('run_id', $runs)->delete();
        DB::table('scrape_url_items')->whereIn('run_id', $runs)->delete();
        DB::table('scrape_run_events')->whereIn('run_id', $runs)->delete();
        $queued = DB::table('discovered_urls')->where('shop_id', $this->shopId)
            ->where('url', 'like', 'https://www.humanitas.lt/produktas/queue-%');
        DB::table('url_classifications')->whereIn('discovered_url_id', (clone $queued)->pluck('id'))->delete();
        $queued->delete();
        DB::table('scrape_runs')->whereIn('id', $runs)->delete();
        DB::table('shop_settings')->where('shop_id', $this->shopId)->where('key', 'download_delay')->delete();
        if ($this->createdShop) {
            DB::table('shops')->where('id', $this->shopId)->delete();
        }
    }

    public function testAnInterruptedScanResumesWithEverythingItHadLeft(): void
    {
        $urls = array_map(
            static fn (int $i): string => "https://www.humanitas.lt/produktas/resume-{$i}",
            range(1, self::URLS),
        );

        $scan = $this->crawl('--max-urls=0', '--urls=' . implode(',', $urls));
        $scan->start();
        $this->waitUntil(fn (): bool => $this->countItems('done') >= 3, 'three scanned URLs', $scan);
        $scan->signal(SIGTERM);
        $scan->wait();

        $run = DB::table('scrape_runs')->where('id', '>', $this->lastRunId)->sole();
        self::assertSame('failed', $run->status);
        self::assertGreaterThan(20, $this->countItems('pending'));

        $resume = $this->crawl('--adopt-run-id=' . Typed::int($run->id));
        $resume->mustRun();

        $run = DB::table('scrape_runs')->where('id', '>', $this->lastRunId)->sole();
        self::assertSame('completed', $run->status);
        self::assertSame(self::URLS, $this->countItems('done'));
        self::assertSame(self::URLS, $run->urls_processed);

        $hits = array_filter(explode("\n", (string) file_get_contents($this->hits)), static fn (string $hit): bool => $hit !== '');
        self::assertEqualsCanonicalizing($urls, array_values(array_unique($hits)));
        self::assertLessThanOrEqual(self::URLS + 1, count($hits), 'only the URL in flight may be fetched twice');
    }

    public function testTheWholeQueueIsWrittenBeforeTheFirstFetch(): void
    {
        $queueSize = 501; // one more than the batch the crawl works through
        DB::insert(
            "insert into discovered_urls (shop_id, url, normalized_url, source, url_type, fail_count, first_seen_at, last_seen_at)
             select ?, u, u, 'sitemap', 'unknown', 0, now(), now()
             from (select 'https://www.humanitas.lt/produktas/queue-' || i as u from generate_series(1, ?::int) i) s",
            [$this->shopId, $queueSize],
        );

        $scan = $this->crawl('--max-urls=0');
        $scan->start();
        $this->waitUntil(fn (): bool => $this->countItems('done') >= 1, 'a scanned URL', $scan);
        $scan->signal(SIGTERM);
        $scan->wait();

        self::assertGreaterThanOrEqual($queueSize, DB::table('scrape_url_items')
            ->where('run_id', '>', $this->lastRunId)->where('shop_id', $this->shopId)->count());
    }

    private function crawl(string ...$arguments): Process
    {
        return new Process(
            [PHP_BINARY, __DIR__ . '/../../bin/crawl', 'scan', '--shop=humanitas', ...$arguments],
            env: [
                'DATABASE_URL' => $this->dsn(),
                'FLARESOLVERR_ENDPOINT' => "http://127.0.0.1:{$this->port}/v1",
                'POST_PHASE_AUTO_TRIGGER' => '0',
            ],
            timeout: 60,
        );
    }

    private function countItems(string $status): int
    {
        return DB::table('scrape_url_items')
            ->where('run_id', '>', $this->lastRunId)
            ->where('shop_id', $this->shopId)
            ->where('status', $status)
            ->count();
    }

    /**
     * @param callable(): bool $condition
     */
    private function waitUntil(callable $condition, string $what, ?Process $process = null): void
    {
        $deadline = microtime(true) + 15;
        while (!$condition()) {
            if (microtime(true) > $deadline || ($process instanceof Process && !$process->isRunning())) {
                self::fail("gave up waiting for {$what}\n" . $process?->getOutput() . $process?->getErrorOutput());
            }
            Sleep::usleep(20_000);
        }
    }

    private function dsn(): string
    {
        return TestDatabase::dsn();
    }
}
