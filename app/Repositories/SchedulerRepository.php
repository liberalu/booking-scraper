<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\CronJob;
use App\Repositories\Contracts\SchedulerRepositoryInterface;
use App\Runs\RunStatus;
use Illuminate\Support\Facades\DB;

final class SchedulerRepository implements SchedulerRepositoryInterface
{
    private const int LOCK_NAMESPACE = 7351;
    private const array POST_PHASES = ['validate', 'match'];

    /**
     * @return iterable<CronJob>
     */
    public function enabledJobs(): iterable
    {
        return CronJob::orderBy('id')->with('shop')->where('enabled', true)->get();
    }

    public function activePhase(CronJob $job): ?string
    {
        $run = DB::table('scrape_runs')
            ->where('shop_id', $job->shop_id)
            ->whereIn('status', RunStatus::ACTIVE)
            ->whereNotIn('phase', self::POST_PHASES)
            ->orderBy('id')
            ->first();

        return DatabaseRow::nullable($run)?->nullableString('phase');
    }

    public function tryAcquireShop(int $shopId): bool
    {
        return DatabaseRow::from(DB::selectOne(
            'select pg_try_advisory_lock(?, ?) as acquired',
            [self::LOCK_NAMESPACE, $shopId],
        ))->bool('acquired');
    }

    public function releaseShop(int $shopId): bool
    {
        return DatabaseRow::from(DB::selectOne(
            'select pg_advisory_unlock(?, ?) as released',
            [self::LOCK_NAMESPACE, $shopId],
        ))->bool('released');
    }
}
