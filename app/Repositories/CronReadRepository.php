<?php

declare(strict_types=1);

namespace App\Repositories;

use App\DTO\ReadModel\CronJobMetrics;
use App\Enums\RunStatus;
use App\Models\CronJob;
use App\Models\ScrapeRun;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class CronReadRepository
{
    private const int AVERAGED_RUNS = 30;

    /**
     * @return list<CronJob>
     */
    public function jobs(): array
    {
        return array_values(CronJob::with(['shop', 'chainTo.shop'])->orderBy('id')->get()->all());
    }

    /**
     * @return list<CronJob>
     */
    public function enabledJobs(): array
    {
        return array_values(CronJob::with('shop')->where('enabled', true)->orderBy('id')->get()->all());
    }

    public function lastCompletedRun(CronJob $job): ?ScrapeRun
    {
        return $this->finished($job)->where('status', RunStatus::Completed->value)->first();
    }

    /**
     * @return list<ScrapeRun>
     */
    public function lastFinishedRuns(CronJob $job, int $limit): array
    {
        return array_values($this->finished($job)->limit($limit)->get()->all());
    }

    /**
     * @return list<ScrapeRun>
     */
    public function finishedRunsSince(CronJob $job, CarbonInterface $since): array
    {
        return array_values($this->finished($job)->where('finished_at', '>=', $since)->get()->all());
    }

    /**
     * @return list<ScrapeRun>
     */
    public function recentRuns(CronJob $job, int $limit): array
    {
        return array_values($this->runs($job)->latest('started_at')->limit($limit)->get()->all());
    }

    /**
     * @return array<string, CronJobMetrics> by metricsKey()
     */
    public function metrics(): array
    {
        $ranked = DB::table('scrape_runs')
            ->select('shop_id', 'phase', 'status', 'started_at', 'finished_at')
            ->selectRaw('row_number() over (
                partition by shop_id, phase order by finished_at desc nulls last, id desc
            ) as terminal_rank')
            ->selectRaw('row_number() over (
                partition by shop_id, phase, status order by finished_at desc nulls last, id desc
            ) as status_rank')
            ->whereIn('status', RunStatus::FINISHED);
        $rows = DB::query()->fromSub($ranked, 'runs')
            ->select('shop_id', 'phase')
            ->selectRaw('bool_or(status = ?) filter (where terminal_rank = 1) as last_succeeded', [RunStatus::Completed->value])
            ->selectRaw(
                'avg(extract(epoch from finished_at - started_at)) filter (where status = ? and status_rank <= ?) as average_duration',
                [RunStatus::Completed->value, self::AVERAGED_RUNS],
            )
            ->groupBy('shop_id', 'phase')
            ->get();
        $metrics = [];
        foreach ($rows as $raw) {
            $row = DatabaseRow::from($raw);
            $metrics[self::metricsKey($row->int('shop_id'), $row->string('phase'))] = new CronJobMetrics(
                $row->nullableBool('last_succeeded'),
                $row->nullableFloat('average_duration'),
            );
        }

        return $metrics;
    }

    public static function metricsKey(int $shopId, string $runPhase): string
    {
        return "{$shopId}:{$runPhase}";
    }

    /**
     * @return Builder<ScrapeRun>
     */
    private function finished(CronJob $job): Builder
    {
        return $this->runs($job)->whereIn('status', RunStatus::FINISHED)->orderByRaw('finished_at desc nulls last');
    }

    /**
     * @return Builder<ScrapeRun>
     */
    private function runs(CronJob $job): Builder
    {
        return ScrapeRun::where('shop_id', $job->shop_id)->where('phase', $job->runPhase());
    }
}
