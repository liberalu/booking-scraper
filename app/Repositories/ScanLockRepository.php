<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ScanLockRepository
{
    private const int SHOP_CRAWL_KEY = 739_102_411;
    private const int SHOP_POST_PHASE_KEY = 739_102_412;

    /**
     * @var array<int, int> shop id by lock key, what this session holds
     */
    private array $held = [];

    public function tryAcquire(int $shopId): bool
    {
        return DatabaseRow::from(DB::selectOne(
            'select pg_try_advisory_xact_lock(?, ?) as locked',
            [$shopId, $this->key()],
        ))->bool('locked');
    }

    public function tryAcquireForSession(int $shopId, bool $postPhase = false): bool
    {
        $locked = DatabaseRow::from(DB::selectOne(
            'select pg_try_advisory_lock(?, ?) as locked',
            [$shopId, $this->key($postPhase)],
        ))->bool('locked');
        if ($locked) {
            $this->held[$this->key($postPhase)] = $shopId;
            DB::connection()->setReconnector($this->reconnect(...));
        }

        return $locked;
    }

    public function release(int $shopId, bool $postPhase = false): bool
    {
        unset($this->held[$this->key($postPhase)]);

        return DatabaseRow::from(DB::selectOne(
            'select pg_advisory_unlock(?, ?) as released',
            [$shopId, $this->key($postPhase)],
        ))->bool('released');
    }

    public function key(bool $postPhase = false): int
    {
        return $postPhase ? self::SHOP_POST_PHASE_KEY : self::SHOP_CRAWL_KEY;
    }

    /**
     * The locks belong to the session, so a new connection has to take them again.
     * It speaks to PDO directly: a failing Eloquent query would reconnect, and end up here again.
     */
    private function reconnect(Connection $connection): void
    {
        try {
            $pdo = DB::reconnect($connection->getName())->getPdo();
            foreach ($this->held as $key => $shopId) {
                $statement = $pdo->prepare('select pg_try_advisory_lock(?, ?)::int');
                $statement->execute([$shopId, $key]);
                if ($statement->fetchColumn() !== 1) {
                    fwrite(STDERR, "  lost the lock of shop {$shopId}: another process took it while the database was away\n");
                }
            }
        } catch (Throwable $throwable) {
            // Without this the next query would connect by itself and skip the locks.
            $connection->disconnect();

            throw $throwable;
        }
    }
}
