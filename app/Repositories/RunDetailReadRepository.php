<?php

declare(strict_types=1);

namespace App\Repositories;

use App\DTO\ReadModel\RunBookPage;
use App\DTO\ReadModel\RunIssueCount;
use App\DTO\ReadModel\RunItemCounts;
use App\Enums\RunBookChange;
use App\Enums\UrlItemStatus;
use App\Models\ScrapeRun;
use App\Models\ScrapeRunEvent;
use App\Models\ShopBook;
use App\Models\ValidationIssue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

final readonly class RunDetailReadRepository
{
    public function itemCounts(ScrapeRun $run): RunItemCounts
    {
        return new RunItemCounts(
            added: $run->createdBooks()->count(),
            updated: $run->bookChanges()->distinct()->count('shop_book_id'),
        );
    }

    /**
     * @return list<RunIssueCount>
     */
    public function issueCounts(ScrapeRun $run): array
    {
        $counts = [];
        foreach ($run->issues()->toBase()->select('field', 'issue')->selectRaw('count(id) as count')
            ->groupBy('field', 'issue')->orderByDesc('count')->get() as $raw) {
            $row = DatabaseRow::from($raw);
            $counts[] = new RunIssueCount($row->string('field'), $row->string('issue'), $row->int('count'));
        }

        return $counts;
    }

    /**
     * @return list<ScrapeRunEvent>
     */
    public function events(ScrapeRun $run): array
    {
        return array_values($run->events()->oldest()->orderBy('id')->get()->all());
    }

    public function pendingCount(ScrapeRun $run): int
    {
        return $run->urlItems()->where('status', UrlItemStatus::Pending->value)->count();
    }

    /**
     * The reason kept with the run's scrape_run_failed issue.
     */
    public function failureReason(ScrapeRun $run): ?string
    {
        return $run->issues()->where('issue', ValidationIssue::ISSUE_SCRAPE_RUN_FAILED)
            ->latest('id')->first()?->raw_value;
    }

    public function books(ScrapeRun $run, RunBookChange $change, int $page, int $perPage): RunBookPage
    {
        $query = match ($change) {
            RunBookChange::Added => ShopBook::query()->where('created_run_id', $run->id),
            RunBookChange::Updated => ShopBook::query()
                ->whereHas('fieldChanges', static fn (Builder $changes): Builder => $changes->where('scrape_run_id', $run->id))
                ->with([
                    'fieldChanges' => static fn (HasMany $changes): HasMany => $changes
                        ->where('scrape_run_id', $run->id)->orderBy('field'),
                ]),
        };
        $total = $query->count();
        $books = $query->with('shop')->orderBy('title')->orderBy('id')->forPage($page, $perPage)->get();

        return new RunBookPage(
            change: $change,
            books: array_values($books->all()),
            total: $total,
            page: $page,
            perPage: $perPage,
        );
    }
}
