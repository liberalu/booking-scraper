<?php

declare(strict_types=1);

namespace App\Services\Books;

use App\DTO\ReadModel\BookListItem;
use App\DTO\ReadModel\BookPage;
use App\DTO\Request\BookQueryInput;
use App\Models\Book;
use App\Repositories\BookListReadRepository;

final readonly class BookListService
{
    public function __construct(
        private BookListReadRepository $books,
    ) {
    }

    public function index(BookQueryInput $input): BookPage
    {
        $page = $this->books->page($input);
        $conflicting = $this->books->conflicting(array_map(static fn (Book $book): int => $book->id, $page->items));

        return new BookPage(
            array_map(
                static fn (Book $book): BookListItem => BookListItem::from($book, in_array($book->id, $conflicting, true)),
                $page->items,
            ),
            $page->total,
            $page->page,
            $page->perPage,
        );
    }
}
