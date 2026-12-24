<?php

declare(strict_types=1);

namespace App\Services\Books;

use App\DTO\Request\BookListingInput;
use App\Exceptions\ActionFailed;
use App\Models\Book;
use App\Models\ShopBook;
use App\Repositories\BookRepository;
use App\Repositories\ShopBookRepository;
use App\Support\Isbn;

final readonly class LinkListingService
{
    public function __construct(
        private BookRepository $books,
        private ShopBookRepository $shopBooks,
    ) {
    }

    /**
     * @return array{shop_book_id: int, book_id: int, shop: string, changed: bool}
     */
    public function link(Book $book, BookListingInput $input): array
    {
        $listing = $this->shopBooks->findByAnyUrl($input->url);
        if (!$listing instanceof ShopBook) {
            throw ActionFailed::notFound([
                'detail' => 'No scraped listing has this URL. Scan it first, then add it here.',
            ]);
        }

        if ($listing->book_id !== null && $listing->book_id !== $book->id) {
            throw ActionFailed::conflict([
                'detail' => [
                    'message' => 'This listing already belongs to another book.',
                    'existing_book_id' => $listing->book_id,
                ],
            ]);
        }

        // Linking across ISBNs is what match_isbn_drift reports, so do not create one by hand.
        $isbn = Isbn::normalize($listing->isbn);
        if ($isbn !== '' && !in_array($isbn, $this->books->isbns($book->id), true)) {
            throw ActionFailed::unprocessable([
                'detail' => "The listing's ISBN {$isbn} is not on this book. Add it with Edit book first.",
            ]);
        }

        $changed = $listing->book_id === null;
        if ($changed) {
            $this->shopBooks->linkCanonical($listing, $book->id);
        }

        return [
            'shop_book_id' => $listing->id,
            'book_id' => $book->id,
            'shop' => $listing->shop->name,
            'changed' => $changed,
        ];
    }
}
