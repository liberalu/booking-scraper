<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Discovery\DiscoveryStrategy;
use App\DTO\ReadModel\Page;
use App\DTO\ReadModel\RunItemCounts;
use App\DTO\ReadModel\RunKpis;
use App\DTO\Request\RunQueryInput;
use App\Models\ScrapeRun;
use App\Runs\RunPhase;
use App\Runs\RunStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

final readonly class RunListReadRepository
{
    private const string ALL = 'all';
    private const string PHASE_CRAWLS = 'crawls';
    private const array WHEN_BOUNDS_HOURS = [
        '1h' => 1,
        '24h' => 24,
        '7d' => 168,
        '30d' => 720,
    ];
    private const array EXACT_PHASES = [
        RunPhase::Scan->value,
        RunPhase::Match->value,
        RunPhase::Validate->value,
        RunPhase::DISCOVER_PREFIX . DiscoveryStrategy::Sitemap->value,
        RunPhase::DISCOVER_PREFIX . DiscoveryStrategy::Categories->value,
        RunPhase::DISCOVER_PREFIX . DiscoveryStrategy::FullCrawl->value,
    ];

    /**
     * @return Page<ScrapeRun>
     */
    public function page(RunQueryInput $input, int $page, int $perPage): Page
    {
        $query = ScrapeRun::query()
            ->select('scrape_runs.*')
            ->join('shops', 'scrape_runs.shop_id', '=', 'shops.id');
        $this->applyFilters($query, $input);
        $total = $query->count('scrape_runs.id');
        $runs = $query->with('shop')->latest('scrape_runs.started_at')->forPage($page, $perPage)->get();

        return new Page(array_values($runs->all()), $total, $page, $perPage);
    }

    public function kpis(CarbonInterface $since): RunKpis
    {
        return new RunKpis(
            runningNow: ScrapeRun::where('status', RunStatus::Running->value)->count(),
            todayTotal: ScrapeRun::where('started_at', '>=', $since)->count(),
            todayOk: ScrapeRun::where('started_at', '>=', $since)->where('status', RunStatus::Completed->value)->count(),
            todayFailed: ScrapeRun::where('started_at', '>=', $since)->where('status', RunStatus::Failed->value)->count(),
            allTime: ScrapeRun::query()->count(),
        );
    }

    /**
     * @param  list<int>  $runIds
     * @return array<int, int>
     */
    public function validationIssueCounts(array $runIds): array
    {
        if ($runIds === []) {
            return [];
        }
        $counts = [];
        foreach (DB::table('validation_issues')
            ->select('last_seen_run_id', DB::raw('count(id) as c'))
            ->whereIn('last_seen_run_id', $runIds)
            ->groupBy('last_seen_run_id')
            ->get() as $raw) {
            $row = DatabaseRow::from($raw);
            $counts[$row->int('last_seen_run_id')] = $row->int('c');
        }

        return $counts;
    }

    /**
     * @param  list<int>  $runIds
     * @return array<int, RunItemCounts>
     */
    public function itemCounts(array $runIds): array
    {
        if ($runIds === []) {
            return [];
        }
        $added = [];
        foreach (DB::table('shop_books')->select('created_run_id', DB::raw('count(id) as c'))
            ->whereIn('created_run_id', $runIds)->groupBy('created_run_id')->get() as $raw) {
            $row = DatabaseRow::from($raw);
            $added[$row->int('created_run_id')] = $row->int('c');
        }
        $updated = [];
        foreach (DB::table('shop_book_changes')->select('scrape_run_id', DB::raw('count(distinct shop_book_id) as c'))
            ->whereIn('scrape_run_id', $runIds)->groupBy('scrape_run_id')->get() as $raw) {
            $row = DatabaseRow::from($raw);
            $updated[$row->int('scrape_run_id')] = $row->int('c');
        }
        $counts = [];
        foreach ($runIds as $runId) {
            $counts[$runId] = new RunItemCounts($added[$runId] ?? 0, $updated[$runId] ?? 0);
        }

        return $counts;
    }

    /**
     * @param Builder<ScrapeRun> $query
     */
    private function applyFilters(Builder $query, RunQueryInput $input): void
    {
        $shop = $input->shop ?? self::ALL;
        $phase = $input->phase ?? self::ALL;
        $status = $input->status ?? self::ALL;
        $hours = self::WHEN_BOUNDS_HOURS[$input->when ?? ''] ?? null;

        if ($shop !== self::ALL) {
            $query->where('shops.name', $shop);
        }
        if ($phase === self::PHASE_CRAWLS) {
            $query->where('scrape_runs.phase', '!=', RunPhase::Validate->value);
        } elseif ($phase === RunPhase::Discover->value) {
            $query->where('scrape_runs.phase', 'like', 'discover\_%');
        } elseif (in_array($phase, self::EXACT_PHASES, true)) {
            $query->where('scrape_runs.phase', $phase);
        } elseif ($phase !== self::ALL) {
            $query->whereRaw('false');
        }
        if ($status !== self::ALL) {
            $query->where('scrape_runs.status', $status);
        }
        if ($hours !== null) {
            $query->where('scrape_runs.started_at', '>=', Date::now('UTC')->subHours($hours));
        }
        if ($input->search !== '') {
            $like = "%{$input->search}%";
            $query->where(function (Builder $nested) use ($like, $input): void {
                $nested->where('shops.name', 'ilike', $like)
                    ->orWhereRaw('scrape_runs.phase::text ilike ?', [$like]);
                if (ctype_digit($input->search)) {
                    $nested->orWhere('scrape_runs.id', (int) $input->search);
                }
            });
        }
    }
}
