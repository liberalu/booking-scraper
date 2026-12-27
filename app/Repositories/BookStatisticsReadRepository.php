<?php

declare(strict_types=1);

namespace App\Repositories;

use App\DTO\ReadModel\BookStatistics;
use App\Enums\DataSource;
use App\Models\Book;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class BookStatisticsReadRepository
{
    public function stats(): BookStatistics
    {
        $listings = DatabaseRow::from(DB::query()
            ->fromSub($this->listedBooks()->selectRaw('count(id) as listings'), 'listed')
            ->selectRaw('count(*) filter (where listings > 1) as multi_shop')
            ->selectRaw('count(*) filter (where listings = 1) as single_shop')
            ->selectRaw('coalesce(sum(listings), 0) as listings')
            ->first());

        return new BookStatistics(
            total: Book::query()->count(),
            enriched: Book::where('data_source', '!=', DataSource::ShopInferred->value)->count(),
            multiShop: $listings->int('multi_shop'),
            singleShop: $listings->int('single_shop'),
            listings: $listings->int('listings'),
            conflicts: DB::query()->fromSub($this->listedBooks()->havingRaw(ShopConflicts::HAVING), 'conflicting')->count(),
        );
    }

    /**
     * @return list<int> newest first
     */
    public function years(): array
    {
        $years = [];
        foreach (Book::query()->select('year')->whereNotNull('year')->distinct()->orderByDesc('year')->get() as $book) {
            $years[] = (int) $book->year;
        }

        return $years;
    }

    /**
     * @return list<string> the most common first
     */
    public function languages(): array
    {
        $languages = [];
        foreach (DB::table('books')
            ->selectRaw('unnest(languages) as name, count(*) as books')
            ->groupBy('name')
            ->orderByDesc('books')
            ->orderBy('name')
            ->get() as $row) {
            $languages[] = DatabaseRow::from($row)->string('name');
        }

        return $languages;
    }

    /**
     * One row per book that a shop sells.
     */
    private function listedBooks(): Builder
    {
        return DB::table('shop_books')->select('book_id')->whereNotNull('book_id')->groupBy('book_id');
    }
}
