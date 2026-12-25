<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Models\Author;
use App\Models\Book;

final readonly class BookListItem
{
    /**
     * @param list<string> $authors
     */
    public function __construct(
        public int $id,
        public string $title,
        public ?int $year,
        public string $dataSource,
        public ?string $libisCode,
        public ?string $publisher,
        public ?string $primaryIsbn,
        public array $authors,
        public int $shopCount,
        public ?float $priceMin,
        public ?float $priceMax,
        public bool $hasConflicts,
    ) {
    }

    public static function from(Book $book, bool $hasConflicts): self
    {
        return new self(
            id: $book->id,
            title: $book->title,
            year: $book->year,
            dataSource: $book->data_source,
            libisCode: $book->libis_code,
            publisher: $book->publisher?->name,
            primaryIsbn: $book->isbns->first()?->isbn,
            authors: array_values($book->authors->map(static fn (Author $author): string => $author->name)->all()),
            shopCount: $book->shop_books_count ?? 0,
            priceMin: self::price($book->shop_books_min_price),
            priceMax: self::price($book->shop_books_max_price),
            hasConflicts: $hasConflicts,
        );
    }

    /**
     * @return array<string, bool|float|int|list<string>|string|null>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'year' => $this->year,
            'data_source' => $this->dataSource,
            'libis_code' => $this->libisCode,
            'publisher' => $this->publisher,
            'primary_isbn' => $this->primaryIsbn,
            'authors' => $this->authors,
            'shop_count' => $this->shopCount,
            'price_min' => $this->priceMin,
            'price_max' => $this->priceMax,
            'has_conflicts' => $this->hasConflicts,
        ];
    }

    private static function price(?string $price): ?float
    {
        return $price === null ? null : (float) $price;
    }
}
