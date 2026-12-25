<?php

declare(strict_types=1);

namespace App\DTO;

final readonly class MatchResult
{
    public function __construct(
        public int $booksLinked,
        public int $authorsLinked,
        public int $booksSynthesized,
    ) {
    }

    /**
     * @return array{books_linked: int, authors_linked: int, books_synthesized: int}
     */
    public function toArray(): array
    {
        return [
            'books_linked' => $this->booksLinked,
            'authors_linked' => $this->authorsLinked,
            'books_synthesized' => $this->booksSynthesized,
        ];
    }
}
