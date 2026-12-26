<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\RunEvent;
use App\Enums\RunPhase;
use App\Enums\RunStatus;
use App\Enums\ScanMode;
use App\Models\CronJob;
use App\Models\ScrapeRun;
use App\Support\CronSchedule;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

final readonly class RunLifecycleRepository
{
    public function __construct(
        private RunFinisherRepository $finisher = new RunFinisherRepository(),
        private RunFailsafeRepository $events = new RunFailsafeRepository(),
    ) {
    }

    public function start(int $shopId, string $phase, ?int $urlsTotal): ScrapeRun
    {
        $pid = getmypid();

        return DB::transaction(function () use ($shopId, $phase, $urlsTotal, $pid): ScrapeRun {
            $run = ScrapeRun::create([
                'shop_id' => $shopId,
                'phase' => $phase,
                'status' => RunStatus::Running->value,
                'started_at' => Date::now('UTC'),
                'last_heartbeat' => Date::now('UTC'),
                'pid' => $pid === false ? null : $pid,
                'urls_total' => $urlsTotal,
            ]);
            $this->events->recordEvent($run->id, RunEvent::Started, [
                'phase' => $phase,
                'urls_total' => $urlsTotal,
            ]);

            return $run;
        });
    }

    public function find(int $runId): ScrapeRun
    {
        return ScrapeRun::findOrFail($runId);
    }

    public function adopt(int $runId): void
    {
        $pid = getmypid();

        ScrapeRun::whereKey($runId)->update([
            'status' => RunStatus::Running->value,
            'finished_at' => null,
            'close_reason' => null,
            'resumable_after_failure' => false,
            'last_heartbeat' => Date::now('UTC'),
            'pid' => $pid === false ? null : $pid,
        ]);
    }

    public function progress(
        int $runId,
        int $processed,
        int $added,
        int $updated,
        int $errors,
    ): void {
        ScrapeRun::whereKey($runId)->update([
            'urls_processed' => $processed,
            'items_added' => $added,
            'items_updated' => $updated,
            'error_count' => $errors,
            'last_heartbeat' => Date::now('UTC'),
        ]);
    }

    public function finish(int $runId, string $status, ?string $closeReason): void
    {
        $this->finisher->finish($runId, $status, $closeReason);
    }

    /**
     * Stamps the job that fired the run, and those whose work the run does as well.
     *
     * @param ?ScanMode $covers null when the run visits only some of the URLs, so it replaces no other job
     */
    public function stampCronJob(
        int $shopId,
        string $phase,
        ?string $strategy,
        ?int $cronJobId,
        ?ScanMode $covers,
    ): void {
        $query = CronJob::where('shop_id', $shopId)->where('phase', $phase);
        if ($phase === RunPhase::Discover->value) {
            // Scan rows carry 'delta' in this column as a label, not a strategy
            // (CronJob::launchStrategy); only discover rows are really keyed by it.
            $query->where('strategy', $strategy);
        }
        $ids = $query->get()->filter(static function (CronJob $job) use ($cronJobId, $covers): bool {
            $mode = CronSchedule::translateArgs($job->args ?? '')['mode'] ?? ScanMode::Delta;

            return $job->id === $cronJobId || $covers === ScanMode::Full || $covers === $mode;
        })->modelKeys();

        CronJob::whereKey($ids)->update([
            'last_run_at' => Date::now('UTC'),
        ]);
    }
}
