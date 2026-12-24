<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Runs\RunLaunchRequest;
use App\Runs\RunPhase;
use App\Support\CrawlSpawner;
use App\Support\Database;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

final class CrawlSpawnerTest extends TestCase
{
    private const string PHP = '/runtime/php';

    public function test_scan_is_routed_to_crawl_with_scan_options(): void
    {
        self::assertSame([
            self::PHP,
            base_path('artisan'),
            'crawler:run',
            'scan',
            '--shop=vaga',
            '--mode=full',
            '--max-urls=0',
            '--cron-job-id=17',
        ], $this->command(new RunLaunchRequest(
            phase: RunPhase::Scan,
            shop: 'vaga',
            mode: 'full',
            cronJobId: 17,
        )));
    }

    public function test_discover_is_routed_to_crawl(): void
    {
        self::assertSame([
            self::PHP,
            base_path('artisan'),
            'crawler:run',
            'discover',
            '--shop=pegasas',
            '--strategy=sitemap',
        ], $this->command(new RunLaunchRequest(
            phase: RunPhase::Discover,
            shop: 'pegasas',
            strategy: 'sitemap',
        )));
    }

    public function test_match_and_validate_use_artisan_commands(): void
    {
        self::assertSame([
            self::PHP,
            base_path('artisan'),
            'books:match',
            '--shop=vaga',
        ], $this->command(new RunLaunchRequest(RunPhase::Match, 'vaga')));

        self::assertSame([
            self::PHP,
            base_path('artisan'),
            'books:validate',
            '--shop=vaga',
        ], $this->command(new RunLaunchRequest(RunPhase::Validate, 'vaga')));
    }

    public function test_adoption_targets_one_run_and_does_not_rebuild_a_scan(): void
    {
        $command = $this->command(new RunLaunchRequest(
            phase: RunPhase::Scan,
            shop: 'vaga',
            adoptRunId: 42,
        ));

        self::assertContains('--adopt-run-id=42', $command);
        self::assertNotContains('--mode=full', $command);
        self::assertContains('--max-urls=0', $command, 'an adopted queue is never capped at the dev default');
    }

    public function test_non_scan_phase_cannot_adopt_a_queue(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RunLaunchRequest(RunPhase::Validate, 'vaga', adoptRunId: 42);
    }

    public function test_launch_request_rejects_conflicting_scan_inputs(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RunLaunchRequest(
            RunPhase::Scan,
            'vaga',
            mode: 'full',
            urls: 'https://example.test/book',
        );
    }

    public function test_spawn_fails_loudly_when_the_log_directory_is_not_writable(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root ignores directory permissions');
        }
        $dir = sys_get_temp_dir().'/spawn-ro-'.bin2hex(random_bytes(4));
        mkdir($dir, 0500);
        $previous = getenv('SPAWN_LOG_DIR');
        putenv("SPAWN_LOG_DIR={$dir}");
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageMatches('/not writable/');
            $this->app->make(CrawlSpawner::class)
                ->spawnRequest(new RunLaunchRequest(RunPhase::Validate, 'vaga'));
        } finally {
            putenv($previous === false ? 'SPAWN_LOG_DIR' : "SPAWN_LOG_DIR={$previous}");
            chmod($dir, 0700);
            rmdir($dir);
        }
    }

    public function test_spawns_target_the_database_the_process_was_booted_with(): void
    {
        $dsn = getenv('TEST_DATABASE_URL');
        self::assertIsString($dsn);
        // Database::boot() is what bin/crawl does: it makes a bare container the
        // global one, so config('database.default') is gone from here on — the
        // post-phase validate spawn used to fail on that inside every crawl.
        Database::boot($dsn);

        self::assertSame($dsn, $this->app->make(CrawlSpawner::class)->databaseUrl());
    }

    /** @return list<string> */
    private function command(RunLaunchRequest $request): array
    {
        return CrawlSpawner::buildCommand(
            $request,
            self::PHP,
            base_path('bin'),
        );
    }
}
