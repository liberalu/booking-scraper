<?php

declare(strict_types=1);

namespace App\DTO\Request;

final readonly class BookListingInput
{
    public function __construct(
        public string $url,
    ) {
    }
}
