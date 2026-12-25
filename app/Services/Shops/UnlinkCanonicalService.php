<?php

declare(strict_types=1);

namespace App\Services\Shops;

use App\DTO\Result\UnlinkedListing;
use App\Models\ShopBook;
use App\Repositories\ShopBookRepository;

final readonly class UnlinkCanonicalService
{
    public function __construct(
        private ShopBookRepository $shopBooks,
    ) {
    }

    public function unlink(ShopBook $shopBook): UnlinkedListing
    {
        $previous = $shopBook->book_id;
        if ($previous !== null) {
            $this->shopBooks->unlinkCanonical($shopBook);
        }

        return new UnlinkedListing($shopBook->id, $previous);
    }
}
