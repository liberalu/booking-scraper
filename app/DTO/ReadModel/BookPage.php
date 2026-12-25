<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class BookPage
{
    public int $pages;

    /**
     * @param list<BookListItem> $books
     */
    public function __construct(
        public array $books,
        public int $total,
        public int $page,
        public int $perPage,
    ) {
        $this->pages = $perPage > 0 ? intdiv($total + $perPage - 1, $perPage) : 1;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'books' => array_map(static fn (BookListItem $book): array => $book->toArray(), $this->books),
            'total' => $this->total,
            'page' => $this->page,
            'per_page' => $this->perPage,
            'pages' => $this->pages,
        ];
    }
}
