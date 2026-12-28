<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Casts\PostgresTextArray;
use App\DTO\IssueFilter;
use App\DTO\ReadModel\IssueStateCounts;
use App\DTO\ReadModel\ListedIssue;
use App\DTO\ReadModel\Page;
use App\Enums\IssueKind;
use App\Enums\IssueSeverity;
use App\Enums\LifecycleState;
use App\Enums\SortDirection;
use App\Support\IssueMetadata;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Validation issues and scrape failures as one list.
 */
final class UnifiedIssueReadRepository
{
    private const array SORT_COLUMNS = [
        'id' => 'id',
        'type' => 'issue',
        'shop' => 'shop_name',
        'book' => 'shop_book_title',
        'sev' => 'severity_rank',
    ];
    private const string DEFAULT_SORT_COLUMN = 'added_at';
    private const int CRITICAL_RANK = 1;

    /**
     * Prefixes of the error reasons that mean the crawler, not one page, is broken.
     */
    private const array CRITICAL_REASONS = ['request_error', 'anti_bot_detected', 'schema_drift'];

    /**
     * @return Page<ListedIssue>
     */
    public function page(IssueFilter $filter, string $sortBy, SortDirection $order, int $page, int $perPage): Page
    {
        $query = DB::query()->fromSub($this->issues($filter, $filter->state), 'issues');
        $total = $query->count();
        $rows = $query
            ->orderBy(self::SORT_COLUMNS[$sortBy] ?? self::DEFAULT_SORT_COLUMN, $order->value)
            ->orderBy('id', $order->value)
            ->orderByRaw('case when kind = ? then 0 else 1 end', [IssueKind::Validation->value])
            ->forPage($page, $perPage)
            ->get();
        $issues = [];
        foreach ($rows as $raw) {
            $issues[] = $this->issue(DatabaseRow::from($raw));
        }

        return new Page($issues, $total, $page, $perPage);
    }

    /**
     * Validation issues and scrape failures number their rows separately, so an id alone does not say which is meant.
     */
    public function failure(int $id): ?ListedIssue
    {
        $filter = new IssueFilter(
            kind: IssueKind::ScrapeFailure,
            state: '',
            shopId: null,
            issueType: '',
            runId: null,
            search: '',
            severity: null,
            urlType: null,
            bookType: null,
        );
        $row = $this->scrapeFailures($filter, '')->where('sf.id', $id)->first();

        return $row === null ? null : $this->issue(DatabaseRow::from($row));
    }

    /**
     * Counts what the filter matches in every state, ignoring the state it asks for.
     */
    public function countByState(IssueFilter $filter): IssueStateCounts
    {
        $counts = [];
        foreach (DB::query()->fromSub($this->issues($filter, ''), 'issues')->select('lifecycle_state')
            ->selectRaw('count(*) as count')->groupBy('lifecycle_state')->get() as $raw) {
            $row = DatabaseRow::from($raw);
            $counts[$row->string('lifecycle_state')] = $row->int('count');
        }

        return new IssueStateCounts(
            new: $counts[LifecycleState::New->value] ?? 0,
            acknowledged: $counts[LifecycleState::Acknowledged->value] ?? 0,
            snoozed: $counts[LifecycleState::Snoozed->value] ?? 0,
            resolved: $counts[LifecycleState::Resolved->value] ?? 0,
        );
    }

    private function issue(DatabaseRow $row): ListedIssue
    {
        $kind = IssueKind::from($row->string('kind'));
        $failureSeverity = $row->int('severity_rank') === self::CRITICAL_RANK ? IssueSeverity::Critical : IssueSeverity::Warning;

        return new ListedIssue(
            id: $row->int('id'),
            kind: $kind,
            url: $row->string('url'),
            field: $row->string('field'),
            issue: $row->string('issue'),
            rawValue: $row->nullableString('raw_value'),
            errorReason: $row->nullableString('error_reason'),
            httpStatus: $row->nullableInt('http_status'),
            runId: $row->int('scrape_run_id'),
            shopBookId: $row->nullableInt('shop_book_id'),
            shopBookTitle: $row->nullableString('shop_book_title'),
            shopId: $row->nullableInt('shop_id'),
            shopName: $row->nullableString('shop_name'),
            urlType: $row->nullableString('url_type'),
            bookType: $row->nullableString('book_type'),
            lifecycleState: $row->string('lifecycle_state'),
            severity: $kind === IssueKind::Validation
                ? IssueMetadata::severity($row->string('issue'))
                : $failureSeverity->value,
            addedAt: $row->value('added_at') === null ? null : $row->dateTime('added_at'),
        );
    }

    private function issues(IssueFilter $filter, string $state): Builder
    {
        return match ($filter->kind) {
            IssueKind::Validation => $this->validationIssues($filter, $state),
            IssueKind::ScrapeFailure => $this->scrapeFailures($filter, $state),
            null => $this->validationIssues($filter, $state)->unionAll($this->scrapeFailures($filter, $state)),
        };
    }

    private function validationIssues(IssueFilter $filter, string $state): Builder
    {
        $query = DB::table('validation_issues as vi')
            ->join('scrape_runs as sr', 'sr.id', '=', 'vi.last_seen_run_id')
            ->leftJoin('shop_books as sb', 'sb.id', '=', 'vi.shop_book_id')
            ->leftJoin('discovered_urls as du', static function (JoinClause $join): void {
                $join->on('du.url', '=', 'vi.url')->on('du.shop_id', '=', 'sr.shop_id');
            })
            ->leftJoin('shops as s', 's.id', '=', 'sr.shop_id')
            ->selectRaw(
                'vi.id, ?::text as kind, vi.url, vi.field, vi.issue,
                vi.raw_value::text as raw_value, null::text as error_reason, null::int as http_status,
                vi.last_seen_run_id as scrape_run_id, vi.shop_book_id, sb.title as shop_book_title,
                sr.shop_id, s.name as shop_name, du.url_type::text as url_type,
                sb.type::text as book_type, vi.lifecycle_state::text as lifecycle_state,
                sr.started_at as added_at,
                case when vi.issue = any(?::text[]) then 1 else 2 end as severity_rank',
                [
                    IssueKind::Validation->value,
                    PostgresTextArray::encode(IssueMetadata::typesWithSeverity(IssueSeverity::Critical)),
                ],
            );

        if ($state === LifecycleState::FILTER_OPEN) {
            $query->where('vi.lifecycle_state', LifecycleState::New->value);
        } elseif (in_array($state, LifecycleState::ALL, true)) {
            $query->where('vi.lifecycle_state', $state);
        }
        if ($filter->severity instanceof IssueSeverity) {
            $query->whereIn('vi.issue', IssueMetadata::typesWithSeverity($filter->severity));
        }
        if ($filter->urlType !== null) {
            $query->where('du.url_type', $filter->urlType);
        }
        if ($filter->bookType !== null) {
            $query->where('sb.type', $filter->bookType);
        }
        $this->applyCommonFilters($query, $filter, 'sr.shop_id', 'vi.last_seen_run_id', 'vi.issue', 'vi.url');

        return $query;
    }

    private function scrapeFailures(IssueFilter $filter, string $state): Builder
    {
        $query = DB::table('scrape_failures as sf')
            ->leftJoin('shop_books as sb', static function (JoinClause $join): void {
                $join->on('sb.shop_id', '=', 'sf.shop_id')->on('sb.url', '=', 'sf.url');
            })
            ->leftJoin('shops as s', 's.id', '=', 'sf.shop_id')
            ->selectRaw("sf.id, ?::text as kind, sf.url, 'response'::text as field,
                coalesce(sf.error_reason, 'unknown') as issue, sf.http_status::text as raw_value,
                sf.error_reason, sf.http_status, sf.run_id as scrape_run_id,
                sb.id as shop_book_id, sb.title as shop_book_title, sf.shop_id, s.name as shop_name,
                null::text as url_type, null::text as book_type,
                sf.lifecycle_state::text as lifecycle_state,
                sf.occurred_at as added_at,
                case when (sf.http_status is null or sf.http_status < 400 or sf.http_status >= 600)
                    and (sf.error_reason like 'request_error%' or sf.error_reason like 'anti_bot_detected%'
                        or sf.error_reason like 'schema_drift%') then 1 else 2 end as severity_rank", [IssueKind::ScrapeFailure->value]);

        if ($state === LifecycleState::FILTER_OPEN) {
            $query->where('sf.lifecycle_state', '!=', LifecycleState::Acknowledged->value);
        } elseif (in_array($state, LifecycleState::ALL, true)) {
            $query->where('sf.lifecycle_state', $state);
        }
        match ($filter->severity) {
            IssueSeverity::Critical => $query->where($this->whereCriticalFailure(...)),
            IssueSeverity::Warning => $query->whereNot($this->whereCriticalFailure(...)),
            IssueSeverity::Info => $query->whereRaw('false'),
            null => $query,
        };
        $this->applyCommonFilters($query, $filter, 'sf.shop_id', 'sf.run_id', 'sf.error_reason', 'sf.url');

        return $query;
    }

    private function whereCriticalFailure(Builder $query): void
    {
        $query->where(static function (Builder $reasons): void {
            foreach (self::CRITICAL_REASONS as $prefix) {
                $reasons->orWhere('sf.error_reason', 'like', "{$prefix}%");
            }
        })->where(static fn (Builder $status): Builder => $status->whereNull('sf.http_status')
            ->orWhere('sf.http_status', '<', 400)->orWhere('sf.http_status', '>=', 600));
    }

    private function applyCommonFilters(
        Builder $query,
        IssueFilter $filter,
        string $shopColumn,
        string $runColumn,
        string $issueColumn,
        string $urlColumn,
    ): void {
        if ($filter->shopId !== null) {
            $query->where($shopColumn, $filter->shopId);
        }
        if ($filter->runId !== null) {
            $query->where($runColumn, $filter->runId);
        }
        if ($filter->issueType !== '') {
            $query->where($issueColumn, $filter->issueType);
        }
        if ($filter->search !== '') {
            $like = "%{$filter->search}%";
            $query->where(static fn (Builder $nested): Builder => $nested->where($urlColumn, 'ilike', $like)
                ->orWhere('sb.title', 'ilike', $like));
        }
    }
}
