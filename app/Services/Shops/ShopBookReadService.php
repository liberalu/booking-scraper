<?php

declare(strict_types=1);

namespace App\Services\Shops;

use App\DTO\ReadModel\ShopBookDetail;
use App\Models\ShopBook;
use App\Models\ShopBookChange;
use App\Repositories\ShopBookReadRepository;
use App\Services\Runs\RunSummaryService;

final readonly class ShopBookReadService
{
    private const int CHANGES_LIMIT = 20;
    private const int RUNS_LIMIT = 20;

    public function __construct(
        private ShopBookReadRepository $books,
        private RunSummaryService $runs,
    ) {
    }

    public function show(ShopBook $book): ShopBookDetail
    {
        $changes = $this->books->changes($book, self::CHANGES_LIMIT);
        $runIds = $this->runIds($book, $changes);

        return new ShopBookDetail(
            book: $book,
            issues: $this->books->issues($book),
            prices: $this->books->prices($book),
            changes: $changes,
            attributes: $this->books->attributes($book),
            url: $this->books->url($book),
            urlCount: $this->books->countUrls($book),
            runCount: count($runIds),
            runs: $this->runs->summarize($this->books->runs($runIds, self::RUNS_LIMIT)),
        );
    }

    /**
     * The runs known to have touched the book: those that changed it and the last that saw it.
     *
     * @param  list<ShopBookChange>  $changes
     * @return list<int>
     */
    private function runIds(ShopBook $book, array $changes): array
    {
        $ids = array_map(static fn (ShopBookChange $change): ?int => $change->scrape_run_id, $changes);
        $ids[] = $book->last_run_id;

        return array_values(array_unique(array_filter($ids, is_int(...))));
    }
}
