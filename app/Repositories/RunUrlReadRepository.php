<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Discovery\DiscoveryStrategy;
use App\Discovery\UrlSource;
use App\DTO\ReadModel\Page;
use App\DTO\ReadModel\RunUrlItem;
use App\DTO\Request\RunQueryInput;
use App\Models\DiscoveredUrl;
use App\Models\ScrapeRun;
use App\Models\ScrapeUrlItem;
use App\Runs\RunPhase;
use App\Runs\UrlItemStatus;
use App\Support\SortDirection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class RunUrlReadRepository
{
    private const string STATUS_ORDER = "case sui.status when '" . UrlItemStatus::Processing->value . "' then 0"
        . " when '" . UrlItemStatus::Pending->value . "' then 1"
        . " when '" . UrlItemStatus::Failed->value . "' then 2"
        . " when '" . UrlItemStatus::Done->value . "' then 3 else 4 end";
    private const array PHASE_TO_SOURCE = [
        RunPhase::DISCOVER_PREFIX . DiscoveryStrategy::Sitemap->value => UrlSource::Sitemap->value,
        RunPhase::DISCOVER_PREFIX . DiscoveryStrategy::Categories->value => UrlSource::Category->value,
        RunPhase::DISCOVER_PREFIX . DiscoveryStrategy::FullCrawl->value => UrlSource::FullCrawl->value,
    ];

    /**
     * @return array<string, int>
     */
    public function breakdown(ScrapeRun $run): array
    {
        $counts = array_fill_keys(UrlItemStatus::ALL, 0);
        foreach ($run->urlItems()->toBase()
            ->select('status')
            ->selectRaw('count(id) as c')
            ->groupBy('status')
            ->get() as $raw) {
            $row = DatabaseRow::from($raw);
            $counts[$row->string('status')] = $row->int('c');
        }

        return $counts;
    }

    /**
     * @param  ?UrlItemStatus  $status  null lists every status
     * @return Page<RunUrlItem>
     */
    public function workList(
        ScrapeRun $run,
        RunQueryInput $input,
        ?UrlItemStatus $status,
        string $sort,
        SortDirection $order,
        int $page,
        int $perPage,
    ): Page {
        $latestFailures = DB::table('scrape_failures')
            ->select('scrape_url_item_id', 'error_reason', 'http_status')
            ->selectRaw(
                'row_number() over (partition by scrape_url_item_id '
                . 'order by occurred_at desc, id desc) as rn',
            )
            ->where('run_id', $run->id);
        $onItem = static function (JoinClause $join): void {
            $join->on('lf.scrape_url_item_id', '=', 'sui.id')->where('lf.rn', 1);
        };

        $query = DB::table('scrape_url_items as sui')
            ->leftJoin('shop_books as sb', static function (JoinClause $join): void {
                $join->on('sb.shop_id', '=', 'sui.shop_id')->on('sb.url', '=', 'sui.url');
            })
            ->where('sui.run_id', $run->id);
        if ($status instanceof UrlItemStatus) {
            $query->where('sui.status', $status->value);
        }
        if ($this->filtersByFailure($input)) {
            $query->joinSub($latestFailures, 'lf', $onItem);
            $this->applyFailureFilters($query, $input);
        } else {
            $query->leftJoinSub($latestFailures, 'lf', $onItem);
        }

        $total = $query->count();
        $rows = $query
            ->select('sui.*', 'sb.title as sb_title', 'sb.id as sb_id', 'lf.error_reason as latest_error_reason')
            ->orderByRaw($this->orderExpression($sort, $order))
            ->orderBy('sui.id')
            ->forPage($page, $perPage)
            ->get();

        return new Page(self::items($rows->all()), $total, $page, $perPage);
    }

    /**
     * @return Page<DiscoveredUrl>
     */
    public function lastSeenBy(ScrapeRun $run, int $page, int $perPage): Page
    {
        $query = DiscoveredUrl::where('last_seen_run_id', $run->id);
        $source = self::PHASE_TO_SOURCE[$run->phase] ?? null;
        if ($source !== null) {
            $query->where('source', $source);
        }
        $total = $query->count();
        $urls = $query
            ->orderByRaw('last_checked_at desc nulls last')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        return new Page(array_values($urls->all()), $total, $page, $perPage);
    }

    /**
     * @param  array<mixed>  $rows  scrape_url_items rows, plus latest_error_reason and optionally the shop book
     * @return list<RunUrlItem>
     */
    public static function items(array $rows): array
    {
        $items = [];
        foreach ($rows as $raw) {
            $row = DatabaseRow::from($raw);
            $item = (new ScrapeUrlItem())->newFromBuilder($row->toArray());
            $items[] = new RunUrlItem(
                item: $item,
                errorReason: $item->status === UrlItemStatus::Failed->value ? $row->nullableString('latest_error_reason') : null,
                title: $row->nullableString('sb_title'),
                shopBookId: $row->nullableInt('sb_id'),
            );
        }

        return $items;
    }

    private function filtersByFailure(RunQueryInput $input): bool
    {
        return $input->errorReasonIsNull || $input->errorReason !== ''
            || $input->httpStatusIsNull || $input->httpStatus !== null;
    }

    private function applyFailureFilters(Builder $query, RunQueryInput $input): void
    {
        if ($input->errorReasonIsNull) {
            $query->whereNull('lf.error_reason');
        } elseif ($input->errorReason !== '') {
            $query->where('lf.error_reason', $input->errorReason);
        }
        if ($input->httpStatusIsNull) {
            $query->whereNull('lf.http_status');
        } elseif ($input->httpStatus !== null) {
            $query->where('lf.http_status', $input->httpStatus);
        }
    }

    /**
     * @return literal-string
     */
    private function orderExpression(string $sort, SortDirection $order): string
    {
        if ($order === SortDirection::Asc) {
            return match ($sort) {
                'id' => 'sui.id asc nulls last',
                'url' => 'sui.url asc nulls last',
                'done' => 'sui.done_at asc nulls last',
                'duration' => 'sui.done_at - sui.claimed_at asc nulls last',
                'status' => self::STATUS_ORDER . ' asc nulls last',
                'http' => 'sui.http_status asc nulls last',
                'url_type' => 'sui.url_type asc nulls last',
                'title' => 'sb.title asc nulls last',
                default => 'sui.claimed_at asc nulls last',
            };
        }

        return match ($sort) {
            'id' => 'sui.id desc nulls last',
            'url' => 'sui.url desc nulls last',
            'done' => 'sui.done_at desc nulls last',
            'duration' => 'sui.done_at - sui.claimed_at desc nulls last',
            'status' => self::STATUS_ORDER . ' desc nulls last',
            'http' => 'sui.http_status desc nulls last',
            'url_type' => 'sui.url_type desc nulls last',
            'title' => 'sb.title desc nulls last',
            default => 'sui.claimed_at desc nulls last',
        };
    }
}
