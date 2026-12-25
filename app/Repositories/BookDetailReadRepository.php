<?php

declare(strict_types=1);

namespace App\Repositories;

use App\DTO\ReadModel\BookContributor;
use App\DTO\ReadModel\DailyPrice;
use App\Models\Book;
use App\Models\ShopBook;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class BookDetailReadRepository
{
    public function withIsbns(Book $book): Book
    {
        return $book->load('isbns');
    }

    public function publisherName(int $publisherId): ?string
    {
        return DatabaseRow::nullable(DB::table('publishers')->where('id', $publisherId)->first())?->string('name');
    }

    public function seriesTitle(int $seriesId): ?string
    {
        return DatabaseRow::nullable(DB::table('series')->where('id', $seriesId)->first())?->string('title');
    }

    /**
     * @return list<BookContributor>
     */
    public function contributors(Book $book): array
    {
        $contributors = [];
        foreach (DB::table('book_authors')
            ->join('authors', 'authors.id', '=', 'book_authors.author_id')
            ->select('authors.name', 'book_authors.role')
            ->where('book_authors.book_id', $book->id)
            ->orderBy('book_authors.role')
            ->orderBy('book_authors.position')
            ->get() as $raw) {
            $row = DatabaseRow::from($raw);
            $contributors[] = new BookContributor($row->string('name'), $row->string('role'));
        }

        return $contributors;
    }

    /**
     * @return list<ShopBook> by shop name
     */
    public function listings(Book $book): array
    {
        return array_values($book->shopBooks()
            ->with('shop')
            ->select('shop_books.*')
            ->join('shops', 'shops.id', '=', 'shop_books.shop_id')
            ->orderBy('shops.name')
            ->get()
            ->all());
    }

    /**
     * @return list<DailyPrice> by shop, then by date
     */
    public function dailyPrices(Book $book, CarbonInterface $since): array
    {
        $prices = [];
        foreach (DB::table('prices')
            ->join('shop_books', 'shop_books.id', '=', 'prices.shop_book_id')
            ->join('shops', 'shops.id', '=', 'shop_books.shop_id')
            ->select('shops.name as shop')
            ->selectRaw("date_trunc('day', prices.scraped_at)::date as day, max(prices.price) as price")
            ->where('shop_books.book_id', $book->id)
            ->where('prices.scraped_at', '>=', $since)
            ->groupBy('shops.name', 'day')
            ->orderBy('shops.name')
            ->orderBy('day')
            ->get() as $raw) {
            $row = DatabaseRow::from($raw);
            $prices[] = new DailyPrice($row->string('shop'), $row->string('day'), $row->float('price'));
        }

        return $prices;
    }
}
