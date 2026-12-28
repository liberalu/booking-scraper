<?php

declare(strict_types=1);

namespace App\Repositories;

use App\DTO\ValidationFinding;
use App\Enums\MatchStatus;
use App\Enums\ShopBookCondition;
use App\Enums\ShopBookType;
use App\Enums\UrlType;
use App\Models\ShopBook;
use Carbon\CarbonInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\LazyCollection;

/**
 * The shop books the validator looks at. Books are streamed: a check may match every book of a shop.
 */
final readonly class ValidationRepository
{
    private const string TABLE = 'shop_books';
    private const int OLDEST_YEAR = 1800;

    /**
     * The linked book has no ISBN naming the same book, an ISBN-10 being the same as its ISBN-13.
     */
    private const string ISBN_NOT_ON_LINKED_BOOK = 'not exists (
        select 1 from book_isbns bi
        where bi.book_id = shop_books.book_id
          and (
            bi.isbn = shop_books.isbn
            or (length(bi.isbn) = 10 and length(shop_books.isbn) = 13
                and substring(shop_books.isbn, 4, 9) = substring(bi.isbn, 1, 9))
            or (length(shop_books.isbn) = 10 and length(bi.isbn) = 13
                and substring(bi.isbn, 4, 9) = substring(shop_books.isbn, 1, 9))
          )
    )';

    public function __construct(
        private ValidationIssueRepository $writer,
        private DatabaseManager $database,
    ) {
    }

    /**
     * @param list<ValidationFinding> $findings
     */
    public function persist(array $findings, int $shopId, int $runId): void
    {
        $this->database->connection()->transaction(function () use ($findings, $shopId, $runId): void {
            $this->writer->upsert(
                array_map(static fn (ValidationFinding $finding): array => $finding->toArray(), $findings),
                $shopId,
                $runId,
            );
            $this->writer->resolveGone($shopId, $runId);
        });
    }

    /**
     * Delists the books whose every URL turned out not to be a product page.
     */
    public function deactivateNonProducts(int $shopId): int
    {
        return $this->liveBooks($shopId)
            ->whereHas('discoveredUrls')
            ->whereDoesntHave('discoveredUrls', static fn (Builder $url): Builder => $url->where('url_type', '!=', UrlType::NonProduct->value))
            ->update([
                'is_active' => false,
                'inactive_since' => Date::now('UTC'),
            ]);
    }

    /**
     * Damaged and signed copies are listings of their own, not duplicates of the regular one.
     *
     * @return LazyCollection<int, ShopBook>
     */
    public function sharingAnIsbn(int $shopId): LazyCollection
    {
        return $this->liveBooks($shopId)
            ->where('condition', ShopBookCondition::New->value)
            ->where('isbn', '!=', '')
            ->whereExists($this->liveTwins($shopId)
                ->whereColumn('twin.isbn', 'shop_books.isbn')
                ->whereRaw("(twin.title ilike '%autograf%') = (shop_books.title ilike '%autograf%')"))
            ->select(['id', 'url', 'isbn'])
            ->cursor();
    }

    /**
     * Editions with different ISBNs are not duplicates.
     *
     * @return LazyCollection<int, ShopBook>
     */
    public function sharingTitleAndAuthor(int $shopId): LazyCollection
    {
        return $this->liveBooks($shopId)
            ->where('condition', ShopBookCondition::New->value)
            ->whereExists($this->liveTwins($shopId)
                ->whereRaw('lower(twin.title) = lower(shop_books.title)')
                ->whereRaw('lower(twin.author) = lower(shop_books.author)')
                ->whereRaw('(twin.isbn = shop_books.isbn or (twin.isbn is null and shop_books.isbn is null))'))
            ->select(['id', 'url', 'title', 'author'])
            ->cursor();
    }

    /**
     * @return LazyCollection<int, ShopBook>
     */
    public function titles(int $shopId): LazyCollection
    {
        return $this->liveBooks($shopId)->select(['id', 'url', 'title'])->cursor();
    }

    /**
     * @return LazyCollection<int, ShopBook>
     */
    public function withoutPrice(int $shopId): LazyCollection
    {
        return $this->booksInStock($shopId)->whereNull('price')->select(['id', 'url'])->cursor();
    }

    /**
     * @return LazyCollection<int, ShopBook>
     */
    public function withoutPriceHistory(int $shopId): LazyCollection
    {
        return $this->booksInStock($shopId)->whereDoesntHave('prices')->select(['id', 'url'])->cursor();
    }

    /**
     * Publishers give audio recordings away, so only there is a zero a real price.
     *
     * @return LazyCollection<int, ShopBook>
     */
    public function withZeroPrice(int $shopId): LazyCollection
    {
        return $this->booksInStock($shopId)
            ->where('price', 0)
            ->where('type', '!=', ShopBookType::Audio->value)
            ->select(['id', 'url'])
            ->cursor();
    }

    /**
     * Books that carry neither an ISBN nor an author nor a year.
     *
     * @return LazyCollection<int, ShopBook>
     */
    public function withoutMetadata(int $shopId): LazyCollection
    {
        return $this->liveBooks($shopId)
            ->where('type', ShopBookType::Book->value)
            ->whereNull(['isbn', 'author', 'year'])
            ->select(['id', 'url', 'title', 'categories', 'format'])
            ->cursor();
    }

    /**
     * @return LazyCollection<int, ShopBook>
     */
    public function nonBooksWithIsbn(int $shopId): LazyCollection
    {
        return $this->liveBooks($shopId)
            ->where('type', ShopBookType::NonBook->value)
            ->whereRaw("isbn ~ '^97[89]'")
            ->select(['id', 'url', 'isbn', 'title', 'categories'])
            ->cursor();
    }

    /**
     * @return LazyCollection<int, ShopBook>
     */
    public function withImplausibleYear(int $shopId): LazyCollection
    {
        return $this->liveBooks($shopId)
            ->whereRaw('(year < ? or year > extract(year from now())::int + 2)', [self::OLDEST_YEAR])
            ->select(['id', 'url', 'year'])
            ->cursor();
    }

    /**
     * Formats such as "17x24" or "170 x 205 mm".
     *
     * @return LazyCollection<int, ShopBook>
     */
    public function withDimensionsAsFormat(int $shopId): LazyCollection
    {
        return $this->liveBooks($shopId)
            ->whereRaw("format ~ '^\\d+.*[xX×].*\\d+'")
            ->select(['id', 'url', 'format'])
            ->cursor();
    }

    /**
     * @return LazyCollection<int, ShopBook>
     */
    public function withUrlOfType(int $shopId, UrlType $type): LazyCollection
    {
        return $this->liveBooks($shopId)
            ->whereHas('discoveredUrls', static fn (Builder $url): Builder => $url->where('url_type', $type->value))
            ->select(['id', 'url'])
            ->cursor();
    }

    /**
     * @return LazyCollection<int, ShopBook>
     */
    public function withoutUrl(int $shopId): LazyCollection
    {
        return $this->liveBooks($shopId)->whereDoesntHave('discoveredUrls')->select(['id', 'url'])->cursor();
    }

    /**
     * Books with a URL other than their own, and all their URLs.
     *
     * @return LazyCollection<int, ShopBook>
     */
    public function withOtherUrls(int $shopId): LazyCollection
    {
        return $this->liveBooks($shopId)
            ->whereHas('discoveredUrls', static fn (Builder $url): Builder => $url->whereColumn('discovered_urls.url', '!=', 'shop_books.url'))
            ->with('discoveredUrls:id,shop_book_id,url')
            ->select(['id', 'url'])
            ->lazyById();
    }

    /**
     * @return LazyCollection<int, ShopBook>
     */
    public function lastSeenBefore(int $shopId, CarbonInterface $horizon): LazyCollection
    {
        return $this->liveBooks($shopId)
            ->where('last_seen_at', '<', $horizon)
            ->select(['id', 'url', 'last_seen_at'])
            ->cursor();
    }

    /**
     * @return LazyCollection<int, ShopBook>
     */
    public function unmatchedWithIsbn(int $shopId): LazyCollection
    {
        return $this->liveBooks($shopId)
            ->where('match_status', MatchStatus::Unmatched->value)
            ->whereNotNull('isbn')
            ->select(['id', 'url', 'isbn'])
            ->cursor();
    }

    /**
     * Books linked to a book that does not have their ISBN.
     *
     * @return Collection<int, ShopBook>
     */
    public function driftedFromLinkedBook(int $shopId): Collection
    {
        return $this->liveBooks($shopId)
            ->where('match_status', MatchStatus::Matched->value)
            ->whereNotNull(['isbn', 'book_id'])
            ->whereRaw(self::ISBN_NOT_ON_LINKED_BOOK)
            ->with('book.isbns')
            ->get(['id', 'url', 'isbn', 'book_id']);
    }

    /**
     * Every read goes through here: a delisted book must never be reported.
     *
     * @return Builder<ShopBook>
     */
    private function liveBooks(int $shopId, string $alias = self::TABLE): Builder
    {
        return ShopBook::from(self::TABLE, $alias)
            ->where("{$alias}.shop_id", $shopId)
            ->where("{$alias}.is_active", true);
    }

    /**
     * For the price checks: a book that is out of stock may have no price.
     *
     * @return Builder<ShopBook>
     */
    private function booksInStock(int $shopId): Builder
    {
        return $this->liveBooks($shopId)->where('in_stock', true);
    }

    /**
     * Other undamaged live books of the shop, to compare a book with.
     *
     * @return Builder<ShopBook>
     */
    private function liveTwins(int $shopId): Builder
    {
        return $this->liveBooks($shopId, 'twin')
            ->whereColumn('twin.id', '!=', 'shop_books.id')
            ->where('twin.condition', ShopBookCondition::New->value);
    }
}
