<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Repositories\RunFailsafeRepository;
use App\Runs\ScanLock;
use App\Support\Database;
use Illuminate\Support\Facades\DB;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;
use Throwable;

final class ScanLockReconnectTest extends TestCase
{
    private const int SHOP_ID = 987_654;

    private ScanLock $lock;
    private PDO $other;

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        $this->lock = new ScanLock();
        // From another database: PostgreSQL will not close the one a session is in.
        $this->other = new RunFailsafeRepository()->connect(
            (string) preg_replace('#/[^/]+$#', '/postgres', TestDatabase::dsn()),
        );
        self::assertTrue($this->lock->tryAcquireForSession(self::SHOP_ID));
    }

    protected function tearDown(): void
    {
        $this->lock->release(self::SHOP_ID);
        DB::purge();
    }

    public function testTheLockIsTakenAgainOnANewConnection(): void
    {
        $this->dropConnection();
        self::assertSame(0, $this->locks());

        self::assertSame(1, DB::scalar('select 1'));

        self::assertSame(1, $this->locks());
    }

    public function testTheLockComesBackEvenWhenTheDatabaseStaysAwayForAWhile(): void
    {
        try {
            $this->allowConnections('false');
            $this->dropConnection();
            self::assertFalse($this->databaseAnswers());
        } finally {
            $this->allowConnections('true');
        }

        self::assertTrue($this->databaseAnswers());
        self::assertSame(1, $this->locks());
    }

    public function testAReleasedLockIsNotTakenAgain(): void
    {
        $this->lock->release(self::SHOP_ID);
        $this->dropConnection();

        self::assertSame(1, DB::scalar('select 1'));

        self::assertSame(0, $this->locks());
    }

    private function databaseAnswers(): bool
    {
        try {
            return DB::scalar('select 1') === 1;
        } catch (Throwable) {
            return false;
        }
    }

    private function dropConnection(): void
    {
        $drop = $this->other->prepare('select pg_terminate_backend(?, 5000)');
        $drop->execute([DB::scalar('select pg_backend_pid()')]);
    }

    private function locks(): int
    {
        $count = $this->other->prepare("select count(*) from pg_locks where locktype = 'advisory' and classid = ?");
        $count->execute([self::SHOP_ID]);

        return (int) $count->fetchColumn();
    }

    private function allowConnections(string $allowed): void
    {
        $database = Database::connectionConfig(TestDatabase::dsn())['database'];
        $this->other->exec("alter database \"{$database}\" with allow_connections {$allowed}");
    }
}
