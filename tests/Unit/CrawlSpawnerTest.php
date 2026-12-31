<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\RunPhase;
use App\Enums\ScanMode;
use App\Runs\RunLaunchRequest;
use App\Support\CrawlSpawner;
use App\Support\Database;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\TestDatabase;
use Tests\TestCase;

final class CrawlSpawnerTest extends TestCase
{
    private const string PHP = '/runtime/php';

    private string $dir = '';

    /**
     * @var array<string, string|false>
     */
    private array $environment = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/spawn-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        if (is_dir($this->dir)) {
            chmod($this->dir, 0700);
            new Filesystem()->deleteDirectory($this->dir);
        }
        parent::tearDown();
    }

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
        mkdir($this->dir, 0500);
        $this->environment('SPAWN_LOG_DIR', $this->dir);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains("Spawn log directory {$this->dir} is not writable by " . get_current_user());
        $this->app->make(CrawlSpawner::class)
            ->spawnRequest(new RunLaunchRequest(RunPhase::Validate, 'vaga'));
    }

    public function testASpawnedCommandGetsItsArgumentsItsDatabaseAndALogOfItsOwn(): void
    {
        mkdir($this->dir, 0700);
        $php = "{$this->dir}/php";
        file_put_contents($php, "#!/bin/sh\nprintf '%s\\n' \"\$DATABASE_URL\" \"\$SPAWN_LOG_DIR\" \"\$@\"\n");
        chmod($php, 0700);
        $this->environment('CRAWLER_PHP_BINARY', $php);
        $this->environment('SPAWN_LOG_DIR', "{$this->dir}/logs/spawn/");
        Database::boot(TestDatabase::dsn());

        $spawned = $this->app->make(CrawlSpawner::class)
            ->spawnRequest(new RunLaunchRequest(RunPhase::Validate, "it's a; shop!", role: '***'));

        self::assertGreaterThan(0, $spawned->pid);
        self::assertMatchesRegularExpression(
            '~^' . preg_quote($this->dir, '~') . '/logs/spawn/spawn-\d{8}-\d{12}-unknown-it-s-a-shop\.log$~',
            $spawned->log,
        );
        self::assertSame(0700, fileperms("{$this->dir}/logs/spawn") & 0777);
        self::assertSame(
            [TestDatabase::dsn(), "{$this->dir}/logs/spawn/", base_path('artisan'), 'books:validate', "--shop=it's a; shop!"],
            $this->finishedLog($spawned->log),
        );
    }

    public function testWithoutAConfiguredLogDirectorySpawnsLogUnderStorage(): void
    {
        $this->environment('SPAWN_LOG_DIR', '');

        self::assertSame(storage_path('logs/spawn'), CrawlSpawner::logDir());
    }

    #[DataProvider('ports')]
    public function testOutsideACrawlTheDashboardsConnectionIsUsed(mixed $port, int $expected): void
    {
        Database::reset();
        config([
            'database.default' => 'live',
            'database.connections.live' => [
                'username' => 'me@home',
                'password' => 'p/w',
                'host' => 'db',
                'database' => 'books',
                'port' => $port,
            ],
        ]);

        self::assertSame(
            "postgresql://me%40home:p%2Fw@db:{$expected}/books",
            $this->app->make(CrawlSpawner::class)->databaseUrl(),
        );
    }

    /**
     * @return iterable<string, array{mixed, int}>
     */
    public static function ports(): iterable
    {
        yield 'a number' => [6543, 6543];
        yield 'text, as the environment gives it' => ['6543', 6543];
        yield 'nothing' => [null, 5432];
    }

    #[DataProvider('missingConnections')]
    public function testAMissingConnectionIsNamed(?string $default, string $message): void
    {
        Database::reset();
        config([
            'database.default' => $default,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains($message);
        $this->app->make(CrawlSpawner::class)->databaseUrl();
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function missingConnections(): iterable
    {
        yield 'no default' => [null, 'The default database connection is not configured.'];
        yield 'an empty default' => ['', 'The default database connection is not configured.'];
        yield 'an unknown default' => ['nowhere', "Database connection 'nowhere' is not configured."];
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

    private function environment(string $name, string $value): void
    {
        $this->environment[$name] ??= getenv($name);
        putenv("{$name}={$value}");
    }

    /**
     * @return list<string>
     */
    private function finishedLog(string $path): array
    {
        $lines = [];
        for ($attempt = 0; $attempt < 100 && count($lines) < 5; $attempt++) {
            Sleep::usleep(20_000);
            $lines = explode("\n", trim((string) file_get_contents($path)));
        }

        return $lines;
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
