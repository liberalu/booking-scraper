<?php

declare(strict_types=1);

namespace App\Repositories;

use App\DTO\ReadModel\IssueGroup;
use App\DTO\ReadModel\IssueStateCounts;
use App\Issues\LifecycleState;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class IssueAggregateReadRepository
{
    /**
     * @return list<IssueGroup> the largest first
     */
    public function groups(bool $isByShop, ?LifecycleState $state, ?int $shopId, ?int $runId): array
    {
        $query = DB::table('validation_issues as vi')
            ->select('vi.issue as issue_type')
            ->groupBy('vi.issue')
            ->orderByRaw('count(*) desc');
        foreach (LifecycleState::cases() as $counted) {
            $query->selectRaw("count(*) filter (where vi.lifecycle_state = ?) as {$counted->value}_count", [$counted->value]);
        }
        if ($isByShop) {
            $query->addSelect(['s.name as shop_name', 's.id as shop_id'])
                ->leftJoin('shops as s', 's.id', '=', 'vi.shop_id')
                ->groupBy('s.name', 's.id')
                ->orderBy('vi.issue');
        }
        if ($shopId !== null) {
            $query->where('vi.shop_id', $shopId);
        }
        if ($state instanceof LifecycleState) {
            $query->where('vi.lifecycle_state', $state->value);
        }
        if ($runId !== null) {
            $query->where('vi.last_seen_run_id', $runId);
        }

        $groups = [];
        foreach ($query->get() as $raw) {
            $row = DatabaseRow::from($raw);
            $groups[] = new IssueGroup(
                issueType: $row->string('issue_type'),
                shopName: $row->nullableString('shop_name'),
                shopId: $row->nullableInt('shop_id'),
                counts: new IssueStateCounts(
                    new: $row->int('new_count'),
                    acknowledged: $row->int('acknowledged_count'),
                    snoozed: $row->int('snoozed_count'),
                    resolved: $row->int('resolved_count'),
                ),
            );
        }

        return $groups;
    }

    /**
     * How many issues of each type were last seen by the runs of each day.
     *
     * @return array<string, array<string, int>> by issue type, then by date
     */
    public function countsByDay(CarbonInterface $since, ?LifecycleState $state): array
    {
        $query = DB::table('validation_issues as vi')
            ->join('scrape_runs as sr', 'sr.id', '=', 'vi.last_seen_run_id')
            ->select('vi.issue as issue_type')
            ->selectRaw('cast(sr.started_at as date) as day')
            ->selectRaw('count(*) as cnt')
            ->where('sr.started_at', '>=', $since)
            ->groupBy('vi.issue', DB::raw('cast(sr.started_at as date)'));
        if ($state instanceof LifecycleState) {
            $query->where('vi.lifecycle_state', $state->value);
        }
        $counts = [];
        foreach ($query->get() as $raw) {
            $row = DatabaseRow::from($raw);
            $counts[$row->string('issue_type')][$row->string('day')] = $row->int('cnt');
        }

        return $counts;
    }
}
