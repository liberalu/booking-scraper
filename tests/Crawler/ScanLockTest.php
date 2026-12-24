<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Runs\ScanLock;
use App\Support\Database;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class ScanLockTest extends TestCase
{
    private static bool $booted = false;

    protected function setUp(): void
    {
        if (!self::$booted) {
            Database::boot(
                TestDatabase::dsn(),
            );
            self::$booted = true;
        }
    }

    protected function tearDown(): void
    {

        while (DB::selectOne('select pg_advisory_unlock(?, ?) as r', [4242, (new ScanLock())->key()])->r) {
        }
    }

    public function testTheKeyIsStableForAPhase(): void
    {

        self::assertGreaterThan(0, (new ScanLock())->key());
        self::assertSame((new ScanLock())->key(), (new ScanLock())->key());
    }

    public function testAllCrawlPhasesShareOneShopLockKey(): void
    {

        self::assertSame((new ScanLock())->key(), (new ScanLock())->key());
    }

    public function testTheKeyStaysInsidePostgresInt4(): void
    {

        $key = (new ScanLock())->key();
        self::assertGreaterThanOrEqual(0, $key);
        self::assertLessThanOrEqual(0x7FFFFFFF, $key);
    }

    public function testAcquireThenReleaseRoundTrips(): void
    {
        self::assertTrue((new ScanLock())->tryAcquireForSession(4242));
        self::assertTrue((new ScanLock())->release(4242));
    }

    public function testReleasingALockWeNeverHeldReportsFalse(): void
    {
        self::assertFalse((new ScanLock())->release(4242));
    }

    public function testASecondProcessIsRefused(): void
    {

        self::assertTrue((new ScanLock())->tryAcquireForSession(4242));

        $script = sprintf(
            '<?php require %s; ' . Database::class . '::boot(%s); '
            . 'var_export((new App\\Runs\\ScanLock)->tryAcquireForSession(4242));',
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            var_export(
                TestDatabase::dsn(),
                true,
            ),
        );
        $file = tempnam(sys_get_temp_dir(), 'locktest') . '.php';
        file_put_contents($file, $script);
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file));
        @unlink($file);

        self::assertStringContainsString('false', $output, 'a second process acquired the lock');

        (new ScanLock())->release(4242);
    }
}
