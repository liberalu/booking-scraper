<?php

declare(strict_types=1);

namespace App\Repositories;

use App\DTO\ReadModel\Page;
use App\DTO\Request\BookQueryInput;
use App\Models\Book;
use App\Models\ShopBook;
use App\Support\Isbn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class BookListReadRepository
{
    /**
     * @return Page<Book> the newest first, with what the list shows of each
     */
    public function page(BookQueryInput $input): Page
    {
        $query = $this->matching($input);
        $total = $query->count();
        $books = $query
            ->with(['isbns', 'authors', 'publisher'])
            ->latest()
            ->orderByDesc('id')
            ->forPage($input->page, $input->perPage)
            ->get()
            // Not withCount(): that would also count for every book the offset skips.
            ->loadCount('shopBooks')
            ->loadMin('newCopies', 'price')
            ->loadMax('newCopies', 'price');

        return new Page(array_values($books->all()), $total, $input->page, $input->perPage);
    }

    /**
     * @param  list<int>  $bookIds
     * @return list<int> those the shops disagree about
     */
    public function conflicting(array $bookIds): array
    {
        return array_values(ShopBook::whereIn('book_id', $bookIds)
            ->groupBy('book_id')
            ->havingRaw(ShopConflicts::HAVING)
            ->get(['book_id'])
            ->map(static fn (ShopBook $listing): int => (int) $listing->book_id)
            ->all());
    }

    /**
     * @return Builder<Book>
     */
    private function matching(BookQueryInput $input): Builder
    {
        $query = Book::query();

        if ($input->dataSource !== null) {
            $query->where('data_source', $input->dataSource);
        }
        if ($input->year !== null) {
            $query->where('year', $input->year);
        }
        if ($input->language !== null) {
            $query->whereRaw('? = any(languages)', [$input->language]);
        }
        if ($input->hasLanguage !== null) {
            $query->whereNull('languages', not: $input->hasLanguage);
        }
        if ($input->hasIsbn !== null) {
            $query->has('isbns', $input->hasIsbn ? '>=' : '<');
        }
        if ($input->hasShops !== null) {
            $query->has('shopBooks', $input->hasShops ? '>=' : '<');
        }
        if ($input->hasConflicts !== null) {
            $conflicting = 'select book_id from shop_books where book_id is not null'
                . ' group by book_id having ' . ShopConflicts::HAVING;
            // Not `id in`: the planner takes the HAVING for a handful of rows and
            // rescans the 13k conflicts per book, 3 s instead of 0.5. `not in` is
            // hashed, `not any` is not.
            $query->whereRaw($input->hasConflicts
                ? "id = any(array({$conflicting}))"
                : "id not in ({$conflicting})");
        }

        if ($input->shopCountMin !== null || $input->shopCountMax !== null) {
            $counts = DB::table('shop_books')
                ->select('book_id')
                ->whereNotNull('book_id')
                ->groupBy('book_id');
            if ($input->shopCountMin !== null) {
                $counts->havingRaw('count(id) >= ?', [$input->shopCountMin]);
            }
            if ($input->shopCountMax !== null) {
                $counts->havingRaw('count(id) <= ?', [$input->shopCountMax]);
            }
            $query->whereIn('id', $counts);
        }

        if ($input->search !== '') {
            $isbn = Isbn::parse($input->search);
            if ($isbn !== null) {
                $query->whereIn(
                    'id',
                    DB::table('book_isbns')->select('book_id')->where('isbn', $isbn),
                );
            } else {
                $like = "%{$input->search}%";
                $query->where(static function (Builder $nested) use ($like): void {
                    $nested->where('title', 'ilike', $like)
                        ->orWhereIn(
                            'id',
                            DB::table('book_authors')
                                ->join('authors', 'authors.id', '=', 'book_authors.author_id')
                                ->select('book_authors.book_id')
                                ->where('authors.name', 'ilike', $like),
                        );
                });
            }
        }

        return $query;
    }
}
