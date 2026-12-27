<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Models\Book;
use App\Models\BookIsbn;
use App\Models\ShopBook;
use App\Support\RunPresenter;
use Illuminate\Support\Carbon;

final readonly class BookDetail
{
    /**
     * @param Book                  $book         with its ISBNs
     * @param list<BookContributor> $contributors
     * @param list<ShopBook>        $listings     by shop name, each with its shop
     */
    public function __construct(
        public Book $book,
        public ?string $publisher,
        public ?string $series,
        public array $contributors,
        public array $listings,
        public ?string $scrapedUrl,
        public ?string $ibibliotekaPageUrl,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $firstSeen = array_map(static fn (ShopBook $listing): Carbon => $listing->first_seen_at, $this->listings);

        return [
            'id' => $this->book->id,
            'title' => $this->book->title,
            'title_full' => $this->book->title_full,
            'data_source' => $this->book->data_source,
            'libis_code' => $this->book->libis_code,
            'year' => $this->book->year,
            'publisher' => $this->publisher,
            'series' => $this->series,
            'release_place' => $this->book->release_place,
            'type' => $this->book->type,
            'format' => $this->book->format,
            'pages' => $this->book->pages,
            'duration' => $this->book->duration,
            'dimensions' => $this->book->dimensions,
            'language' => $this->book->language,
            'languages' => $this->book->languages,
            'translated_from' => $this->book->translated_from,
            'description' => $this->book->description,
            'cover_url' => $this->book->cover_url,
            'udc_codes' => $this->book->udc_codes,
            'subjects' => $this->book->subjects,
            'audience' => $this->book->audience,
            'edition' => $this->book->edition,
            'work_code' => $this->book->work_code,
            'work_title' => $this->book->work_title,
            'original_title' => $this->book->original_title,
            'binding' => $this->book->binding,
            'isbns' => array_values($this->book->isbns->map(static fn (BookIsbn $isbn): array => [
                'isbn' => $isbn->isbn,
                'type' => $isbn->isbn_type,
            ])->all()),
            'authors' => array_map(static fn (BookContributor $contributor): array => $contributor->toArray(), $this->contributors),
            'first_matched_at' => $firstSeen === [] ? null : RunPresenter::iso(min($firstSeen)),
            'scraped_url' => $this->scrapedUrl,
            'ibiblioteka_page_url' => $this->ibibliotekaPageUrl,
            'shops' => array_map($this->listing(...), $this->listings),
        ];
    }

    /**
     * @return array<string, bool|int|string|null>
     */
    private function listing(ShopBook $listing): array
    {
        return [
            'shop' => $listing->shop->name,
            'shop_book_id' => $listing->id,
            'url' => $listing->url,
            'price' => $listing->price,
            'in_stock' => $listing->in_stock,
            'last_seen_at' => RunPresenter::iso($listing->last_seen_at),
            'first_seen_at' => RunPresenter::iso($listing->first_seen_at),
            'is_active' => $listing->is_active,
            'match_status' => $listing->match_status,
            'title' => $listing->title,
            'author' => $listing->author,
            'year' => $listing->year,
            'isbn' => $listing->isbn,
            'publisher' => $listing->publisher,
            'format' => $listing->format,
            'match_method' => $listing->match_method,
            'condition' => $listing->condition,
        ];
    }
}
