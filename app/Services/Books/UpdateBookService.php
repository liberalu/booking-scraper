<?php

declare(strict_types=1);

namespace App\Services\Books;

use App\DTO\Request\BookUpdateInput;
use App\Exceptions\ActionFailed;
use App\Models\Book;
use App\Repositories\BookRepository;
use App\Support\Isbn;

final readonly class UpdateBookService
{
    public function __construct(
        private BookRepository $books,
    ) {
    }

    /**
     * @return array{id: int, title: string}
     */
    public function update(Book $book, BookUpdateInput $input): array
    {
        $current = $this->books->isbns($book->id);
        $isbns = [];
        foreach ($input->isbns as $raw) {
            // An ISBN the book already has is kept as stored, even if it would not be accepted today.
            $isbn = in_array($raw, $current, true) ? $raw : Isbn::parse($raw);
            if ($isbn === null) {
                throw ActionFailed::unprocessable([
                    'detail' => "Invalid ISBN \"{$raw}\" (expected 10 or 13 digits)",
                ]);
            }

            $owner = $this->books->ownerIdForIsbn($isbn);
            if ($owner !== null && $owner !== $book->id) {
                throw ActionFailed::conflict([
                    'detail' => [
                        'message' => "ISBN {$isbn} already belongs to another book.",
                        'existing_book_id' => $owner,
                    ],
                ]);
            }
            $isbns[] = $isbn;
        }

        $title = trim($input->title);
        $this->books->update(
            $book->id,
            $title,
            array_values(array_unique($isbns)),
            $input->authors,
            $input->publisher,
            $input->year,
        );

        return [
            'id' => $book->id,
            'title' => $title,
        ];
    }
}
