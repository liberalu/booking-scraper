<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Models\Book;
use App\Models\BookIsbn;

/**
 * A shop book whose ISBN is not among those of the book it is linked to.
 */
final readonly class IsbnDrift
{
    public function __construct(
        public ?string $shopIsbn,
        public ?string $bookIsbn,
        public Book $book,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'sb_isbn' => $this->shopIsbn,
            'book_isbn' => $this->bookIsbn,
            'book_id' => $this->book->id,
            'book_title' => $this->book->title,
            'book_isbns' => array_values($this->book->isbns->map(static fn (BookIsbn $isbn): string => $isbn->isbn)->all()),
        ];
    }
}
