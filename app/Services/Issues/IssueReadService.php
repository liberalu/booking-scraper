<?php

declare(strict_types=1);

namespace App\Services\Issues;

use App\DTO\IssueFilter;
use App\DTO\ReadModel\IsbnDrift;
use App\DTO\ReadModel\IssueDetail;
use App\DTO\ReadModel\IssueGroup;
use App\DTO\ReadModel\IssueList;
use App\DTO\ReadModel\ListedIssue;
use App\DTO\Request\IssueQueryInput;
use App\Enums\IssueKind;
use App\Enums\IssueSeverity;
use App\Enums\LifecycleState;
use App\Enums\SortDirection;
use App\Enums\ValidatorIssueType;
use App\Exceptions\ActionFailed;
use App\Models\Book;
use App\Models\ShopBook;
use App\Models\ValidationIssue;
use App\Repositories\IssueAggregateReadRepository;
use App\Repositories\IssueDetailReadRepository;
use App\Repositories\ShopRepository;
use App\Repositories\UnifiedIssueReadRepository;
use Illuminate\Support\Facades\Date;

final readonly class IssueReadService
{
    public const string GROUP_BY_TYPE = 'type';
    public const string GROUP_BY_TYPE_AND_SHOP = 'type_shop';

    /**
     * What the dashboard sends for "do not filter".
     */
    private const array NO_FILTER = ['', 'all', 'any'];

    private const int DEFAULT_PER_PAGE = 30;
    private const int MAX_PER_PAGE = 200;
    private const int DEFAULT_TREND_DAYS = 14;

    public function __construct(
        private UnifiedIssueReadRepository $issues,
        private IssueAggregateReadRepository $aggregates,
        private IssueDetailReadRepository $details,
        private ShopRepository $shops,
    ) {
    }

    public function index(IssueQueryInput $input): IssueList
    {
        $filter = new IssueFilter(
            kind: IssueKind::tryFrom($input->kind ?? ''),
            state: $input->state ?? LifecycleState::New->value,
            shopId: $this->shops->filterId($input->shop),
            issueType: $input->issueType,
            runId: $input->runId,
            search: $input->search,
            severity: IssueSeverity::tryFrom($input->severity),
            urlType: $this->filterValue($input->urlType),
            bookType: $this->filterValue($input->bookType),
        );

        return new IssueList(
            issues: $this->issues->page(
                $filter,
                sortBy: $input->sortBy ?? '',
                order: SortDirection::fromInput($input->order),
                page: max(1, $input->page ?? 1),
                perPage: clamp($input->perPage ?? self::DEFAULT_PER_PAGE, 1, self::MAX_PER_PAGE),
            ),
            counts: $this->issues->countByState($filter),
            kind: $filter->kind,
        );
    }

    /**
     * @return list<IssueGroup>
     */
    public function groups(IssueQueryInput $input): array
    {
        return $this->aggregates->groups(
            isByShop: $input->groupBy === self::GROUP_BY_TYPE_AND_SHOP,
            state: LifecycleState::tryFrom($input->state ?? ''),
            shopId: $this->shops->filterId($input->shop),
            runId: $input->runId,
        );
    }

    /**
     * @return array<string, list<int>> issues per day by type, oldest day first
     */
    public function trend(IssueQueryInput $input): array
    {
        $days = max(1, $input->days ?? self::DEFAULT_TREND_DAYS);
        $start = Date::now('UTC')->startOfDay()->subDays($days - 1);
        $state = $input->state ?? LifecycleState::New->value;
        $counts = $this->aggregates->countsByDay(
            $start,
            $state === LifecycleState::FILTER_OPEN ? LifecycleState::New : LifecycleState::tryFrom($state),
        );
        $dates = array_map(static fn (int $day): string => $start->copy()->addDays($day)->toDateString(), range(0, $days - 1));

        return array_map(
            static fn (array $byDate): array => array_map(static fn (string $date): int => $byDate[$date] ?? 0, $dates),
            $counts,
        );
    }

    public function show(ValidationIssue $issue): IssueDetail
    {
        $this->details->withContext($issue);
        $discoveredUrl = $issue->discoveredUrl;
        if ($discoveredUrl === null && $issue->url !== '') {
            $discoveredUrl = $this->details->discoveredUrl($issue->url, $issue->lastSeenRun->shop_id);
        }
        $shopBook = $issue->shopBook ?? $discoveredUrl?->shopBook;

        return new IssueDetail(
            issue: $issue,
            discoveredUrl: $discoveredUrl,
            shopBook: $shopBook,
            isbnDrift: $issue->issue === ValidatorIssueType::MatchIsbnDrift->value && $shopBook !== null
                ? $this->isbnDrift($issue, $shopBook)
                : null,
        );
    }

    public function showFailure(int $failureId): ListedIssue
    {
        return $this->issues->failure($failureId) ?? throw ActionFailed::notFound([
            'detail' => 'Issue not found',
        ]);
    }

    private function isbnDrift(ValidationIssue $issue, ShopBook $shopBook): ?IsbnDrift
    {
        $book = $shopBook->book_id === null ? null : $this->details->bookWithIsbns($shopBook->book_id);
        if (!$book instanceof Book) {
            return null;
        }
        $isbns = array_map(trim(...), explode(ValidationIssue::ISBN_DRIFT_SEPARATOR, $issue->raw_value ?? '', 2));
        $bookIsbn = $isbns[1] ?? '';

        return new IsbnDrift(
            shopIsbn: $isbns[0] === '' ? $shopBook->isbn : $isbns[0],
            bookIsbn: $bookIsbn === '' ? null : $bookIsbn,
            book: $book,
        );
    }

    private function filterValue(?string $value): ?string
    {
        return in_array($value, self::NO_FILTER, true) ? null : $value;
    }
}
