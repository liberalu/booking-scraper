<?php

declare(strict_types=1);

namespace App\DTO\Request;

final readonly class BookUpdateInput
{
    /**
     * @param  list<string>  $isbns
     * @param  list<string>  $authors
     */
    public function __construct(
        public string $title,
        public array $isbns,
        public ?int $year,
        public array $authors,
        public string $publisher,
    ) {
    }
}
