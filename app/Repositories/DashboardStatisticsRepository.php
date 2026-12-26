<?php

declare(strict_types=1);

namespace App\Repositories;

use App\DTO\ReadModel\CatalogueTotals;
use App\DTO\ReadModel\FieldCompleteness;
use App\DTO\ReadModel\IssueTypeCount;
use App\DTO\ReadModel\ShopStats;
use App\Enums\LifecycleState;
use App\Enums\RunEvent;
use App\Enums\RunStatus;
use App\Enums\UrlItemStatus;
use App\Models\Price;
use App\Models\ScrapeRun;
use App\Models\ShopBook;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

final class DashboardStatisticsRepository
{
    public function catalogueTotals(): CatalogueTotals
    {
        return new CatalogueTotals(
            shopBooks: ShopBook::query()->count(),
            activeShopBooks: ShopBook::where('is_active', true)->count(),
            withIsbn: ShopBook::whereNotNull('isbn')->count(),
            prices: Price::query()->count(),
        );
    }

    /**
     * @param  list<literal-string>  $fields  shop_books columns
     * @param  ?int  $shopId  null counts every shop
     * @return list<FieldCompleteness>
     */
    public function completeness(array $fields, ?int $shopId = null): array
    {
        $query = DB::table('shop_books')->selectRaw('count(*) as total');
        foreach ($fields as $field) {
            $query->selectRaw("count({$field}) as {$field}");
        }
        if ($shopId !== null) {
            $query->where('shop_id', $shopId);
        }
        $row = DatabaseRow::from($query->first());

        return array_map(
            static fn (string $field): FieldCompleteness => new FieldCompleteness($field, $row->int($field), $row->int('total')),
            $fields,
        );
    }

    /**
     * @return list<int>
     */
    public function scrapeActivityByDay(int $days = 14): array
    {
        $cutoff = Date::now('UTC')->subDays($days);

        $rows = DB::select(
            "select date(started_at at time zone 'UTC') as day,
                    sum(items_added + items_updated) as items
             from scrape_runs
             where started_at >= ? and status = ?
             group by day
             order by day",
            [$cutoff, RunStatus::Completed->value],
        );

        $byDay = [];
        foreach ($rows as $raw) {
            $row = DatabaseRow::from($raw);
            $byDay[$row->string('day')] = $row->int('items');
        }

        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $day = Date::now('UTC')->subDays($days - 1 - $i)->toDateString();
            $out[] = $byDay[$day] ?? 0;
        }

        return $out;
    }

    /**
     * @return array<int, ShopStats> by shop id
     */
    public function shopStatsByShop(): array
    {
        $bookStats = DB::table('shop_books')
            ->select('shop_id')
            ->selectRaw('count(*) as shop_books')
            ->selectRaw('count(*) filter (where is_active = true) as active')
            ->groupBy('shop_id');
        $urlStats = DB::table('discovered_urls')
            ->select('shop_id')->selectRaw('count(*) as discovered_urls')->groupBy('shop_id');
        $priceStats = DB::table('prices as p')
            ->join('shop_books as sb', 'sb.id', '=', 'p.shop_book_id')
            ->select('sb.shop_id')->selectRaw('count(*) as prices')->groupBy('sb.shop_id');
        $issueStats = DB::table('validation_issues')
            ->select('shop_id')->selectRaw('count(*) as issues')
            ->where('lifecycle_state', LifecycleState::New->value)->groupBy('shop_id');

        $stats = [];
        foreach (DB::table('shops as s')
            ->leftJoinSub($bookStats, 'bs', 'bs.shop_id', '=', 's.id')
            ->leftJoinSub($urlStats, 'us', 'us.shop_id', '=', 's.id')
            ->leftJoinSub($priceStats, 'ps', 'ps.shop_id', '=', 's.id')
            ->leftJoinSub($issueStats, 'isx', 'isx.shop_id', '=', 's.id')
            ->get([
                's.id', 'bs.shop_books', 'bs.active', 'us.discovered_urls', 'ps.prices', 'isx.issues',
            ]) as $raw) {
            $row = DatabaseRow::from($raw);
            $stats[$row->int('id')] = new ShopStats(
                shopBooks: $row->nullableInt('shop_books') ?? 0,
                active: $row->nullableInt('active') ?? 0,
                discoveredUrls: $row->nullableInt('discovered_urls') ?? 0,
                prices: $row->nullableInt('prices') ?? 0,
                newIssues: $row->nullableInt('issues') ?? 0,
            );
        }

        return $stats;
    }

    /**
     * @return list<IssueTypeCount> most frequent first
     */
    public function newIssuesByType(): array
    {
        $counts = [];
        foreach (DB::table('validation_issues')
            ->select('issue')
            ->selectRaw('count(id) as count')
            ->where('lifecycle_state', LifecycleState::New->value)
            ->groupBy('issue')
            ->orderByRaw('count(id) desc')
            ->get() as $raw) {
            $row = DatabaseRow::from($raw);
            $counts[] = new IssueTypeCount($row->string('issue'), $row->int('count'));
        }

        return $counts;
    }

    /**
     * @param  list<int>  $runIds
     * @return array<int, int>
     */
    public function runTerminalCounts(array $runIds): array
    {
        if ($runIds === []) {
            return [];
        }

        $rows = DB::table('scrape_url_items')
            ->select('run_id', DB::raw('count(id) as c'))
            ->whereIn('run_id', $runIds)
            ->whereIn('status', UrlItemStatus::FINISHED)
            ->groupBy('run_id')
            ->get();
        $counts = [];
        foreach ($rows as $raw) {
            $row = DatabaseRow::from($raw);
            $counts[$row->int('run_id')] = $row->int('c');
        }

        return $counts;
    }

    /**
     * @param  list<int>  $runIds
     * @return array<int, true>
     */
    public function rescrapeFlags(array $runIds): array
    {
        if ($runIds === []) {
            return [];
        }

        $rows = DB::table('scrape_run_events')
            ->select('run_id')
            ->selectRaw("(payload->>'rescrape')::boolean as flag")
            ->where('event_type', RunEvent::Started->value)
            ->whereIn('run_id', $runIds)
            ->get();

        $out = [];
        foreach ($rows as $raw) {
            $row = DatabaseRow::from($raw);
            if ($row->nullableBool('flag') === true) {
                $out[$row->int('run_id')] = true;
            }
        }

        return $out;
    }

    /**
     * @param  ?int  $shopId  null lists the runs of every shop
     * @return list<ScrapeRun> newest first
     */
    public function recentRuns(int $limit, ?int $shopId = null): array
    {
        $query = ScrapeRun::with('shop')->latest('started_at')->limit($limit);
        if ($shopId !== null) {
            $query->where('shop_id', $shopId);
        }

        return array_values($query->get()->all());
    }
}
