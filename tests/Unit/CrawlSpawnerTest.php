<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\RunPhase;
use App\Enums\ScanMode;
use App\Runs\RunLaunchRequest;
use App\Support\CrawlSpawner;
use App\Support\Database;
use InvalidArgumentException;
use RuntimeException;
use Tests\Support\TestDatabase;
use Tests\TestCase;

final class CrawlSpawnerTest extends TestCase
{
    private const string PHP = '/runtime/php';

    public function testScanIsRoutedToCrawlWithScanOptions(): void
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
            mode: ScanMode::Full,
            cronJobId: 17,
        )));
    }

    public function testDiscoverIsRoutedToCrawl(): void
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

    public function testMatchAndValidateUseArtisanCommands(): void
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

    public function testAdoptionTargetsOneRunAndDoesNotRebuildAScan(): void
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

    public function testNonScanPhaseCannotAdoptAQueue(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RunLaunchRequest(RunPhase::Validate, 'vaga', adoptRunId: 42);
    }

    public function testLaunchRequestRejectsConflictingScanInputs(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RunLaunchRequest(
            RunPhase::Scan,
            'vaga',
            mode: ScanMode::Full,
            urls: 'https://example.test/book',
        );
    }

    public function testSpawnFailsLoudlyWhenTheLogDirectoryIsNotWritable(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root ignores directory permissions');
        }
        $dir = sys_get_temp_dir() . '/spawn-ro-' . bin2hex(random_bytes(4));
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

    public function testSpawnsTargetTheDatabaseTheProcessWasBootedWith(): void
    {
        $dsn = TestDatabase::dsn();
        // Database::boot() is what bin/crawl does: it makes a bare container the
        // global one, so config('database.default') is gone from here on — the
        // post-phase validate spawn used to fail on that inside every crawl.
        Database::boot($dsn);

        self::assertSame($dsn, $this->app->make(CrawlSpawner::class)->databaseUrl());
    }

    /**
     * @return list<string>
     */
    private function command(RunLaunchRequest $request): array
    {
        return CrawlSpawner::buildCommand(
            $request,
            self::PHP,
            base_path('bin'),
        );
    }
}
