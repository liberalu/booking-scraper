<?php

declare(strict_types=1);

namespace App\Repositories;

use App\DTO\ReadModel\FailureExample;
use App\DTO\ReadModel\FailureGroup;
use App\DTO\ReadModel\RunUrlItem;
use App\Issues\LifecycleState;
use App\Models\ScrapeRun;
use App\Models\ScrapeUrlItem;
use App\Runs\UrlItemStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class RunLiveReadRepository
{
    private const int RECURRENCE_LOOKBACK_RUNS = 5;
    private const int FAILURE_EXAMPLES = 3;
    private const string UNACKNOWLEDGED = "sum(case when lf.lifecycle_state != '" . LifecycleState::Acknowledged->value . "' then 1 else 0 end)";
    private const string ACKNOWLEDGED = "sum(case when lf.lifecycle_state = '" . LifecycleState::Acknowledged->value . "' then 1 else 0 end)";

    /**
     * @return list<ScrapeUrlItem>
     */
    public function inFlight(ScrapeRun $run, int $limit): array
    {
        return array_values($run->urlItems()
            ->where('status', UrlItemStatus::Processing->value)
            ->oldest('claimed_at')
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->all());
    }

    public function countFinishedSince(ScrapeRun $run, UrlItemStatus $status, CarbonInterface $since): int
    {
        return $run->urlItems()->where('status', $status->value)->where('done_at', '>', $since)->count();
    }

    /**
     * @return list<FailureGroup>
     */
    public function failureGroups(ScrapeRun $run, bool $includeAcknowledged): array
    {
        $groups = DB::query()
            ->fromSub($this->latestFailures($run), 'lf')
            ->join('scrape_url_items as sui', 'sui.id', '=', 'lf.scrape_url_item_id')
            ->select('lf.error_reason', 'lf.http_status')
            ->selectRaw(self::UNACKNOWLEDGED . ' as unacked_count')
            ->selectRaw(self::ACKNOWLEDGED . ' as acked_count')
            ->selectRaw('max(sui.attempts) as max_attempts')
            ->selectRaw('sum(case when sui.attempts >= ? then 1 else 0 end) as capped_count', [RunReconcilerRepository::RETRY_CAP])
            ->where('lf.rn', 1)
            ->where('sui.status', UrlItemStatus::Failed->value)
            ->groupBy('lf.error_reason', 'lf.http_status')
            ->unless($includeAcknowledged, static fn (Builder $query): Builder => $query->havingRaw(self::UNACKNOWLEDGED . ' > 0'))
            ->orderByRaw(self::UNACKNOWLEDGED . ' desc')
            ->orderByRaw(self::ACKNOWLEDGED . ' desc')
            ->get();
        if ($groups->isEmpty()) {
            return [];
        }

        $recurrences = $this->recurrences($run);
        $examples = $this->failureExamples($run, $includeAcknowledged);
        $result = [];
        foreach ($groups as $raw) {
            $row = DatabaseRow::from($raw);
            $key = $this->failureKey($row);
            $result[] = new FailureGroup(
                reason: $row->nullableString('error_reason'),
                httpStatus: $row->nullableInt('http_status'),
                unacknowledged: $row->int('unacked_count'),
                acknowledged: $row->int('acked_count'),
                recurringInRuns: $recurrences[$key] ?? 0,
                maxAttempts: $row->int('max_attempts'),
                capped: $row->int('capped_count'),
                examples: $examples[$key] ?? [],
            );
        }

        return $result;
    }

    /**
     * @return list<RunUrlItem>
     */
    public function recentActivity(ScrapeRun $run, int $limit): array
    {
        $rows = DB::table('scrape_url_items as sui')
            ->leftJoinSub($this->latestFailures($run), 'lf', static function (JoinClause $join): void {
                $join->on('lf.scrape_url_item_id', '=', 'sui.id')->where('lf.rn', 1);
            })
            ->select('sui.*', 'lf.error_reason as latest_error_reason')
            ->where('sui.run_id', $run->id)
            ->whereIn('sui.status', UrlItemStatus::FINISHED)
            ->whereNotNull('sui.done_at')
            ->latest('sui.done_at')
            ->orderByDesc('sui.id')
            ->limit($limit)
            ->get();

        return RunUrlReadRepository::items($rows->all());
    }

    /**
     * How many of the shop's previous runs had each failure.
     *
     * @return array<string, int>
     */
    private function recurrences(ScrapeRun $run): array
    {
        $previousRuns = ScrapeRun::where('shop_id', $run->shop_id)
            ->where('id', '!=', $run->id)
            ->latest('started_at')
            ->limit(self::RECURRENCE_LOOKBACK_RUNS)
            ->pluck('id');
        $rows = DB::table('scrape_failures')
            ->select('error_reason', 'http_status')
            ->selectRaw('count(distinct run_id) as recurring_count')
            ->whereIn('run_id', $previousRuns)
            ->groupBy('error_reason', 'http_status')
            ->get();
        $recurrences = [];
        foreach ($rows as $raw) {
            $row = DatabaseRow::from($raw);
            $recurrences[$this->failureKey($row)] = $row->int('recurring_count');
        }

        return $recurrences;
    }

    /**
     * @return array<string, list<FailureExample>>
     */
    private function failureExamples(ScrapeRun $run, bool $includeAcknowledged): array
    {
        $ranked = DB::query()
            ->fromSub($this->latestFailures($run), 'lf')
            ->join('scrape_url_items as sui', 'sui.id', '=', 'lf.scrape_url_item_id')
            ->select('sui.url', 'lf.error_detail', 'lf.error_reason', 'lf.http_status')
            ->selectRaw('row_number() over (
                partition by lf.error_reason, lf.http_status order by sui.id
            ) as example_rank')
            ->where('lf.rn', 1)
            ->where('sui.status', UrlItemStatus::Failed->value)
            ->unless($includeAcknowledged, static fn (Builder $query): Builder => $query
                ->where('lf.lifecycle_state', '!=', LifecycleState::Acknowledged->value));
        $examples = [];
        foreach (DB::query()->fromSub($ranked, 'examples')
            ->where('example_rank', '<=', self::FAILURE_EXAMPLES)
            ->orderBy('example_rank')
            ->get() as $raw) {
            $row = DatabaseRow::from($raw);
            $examples[$this->failureKey($row)][] = new FailureExample($row->string('url'), $row->nullableString('error_detail'));
        }

        return $examples;
    }

    /**
     * The run's failures, the newest of each URL having rn = 1.
     */
    private function latestFailures(ScrapeRun $run): Builder
    {
        return DB::table('scrape_failures')
            ->select('scrape_url_item_id', 'error_reason', 'http_status', 'lifecycle_state', 'error_detail')
            ->selectRaw(
                'row_number() over (partition by scrape_url_item_id '
                . 'order by occurred_at desc, id desc) as rn',
            )
            ->where('run_id', $run->id);
    }

    private function failureKey(DatabaseRow $row): string
    {
        return json_encode([$row->nullableString('error_reason'), $row->nullableInt('http_status')], JSON_THROW_ON_ERROR);
    }
}
