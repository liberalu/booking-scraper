<?php

declare(strict_types=1);

namespace App\DTO;

final readonly class FetchedPage
{
    public function __construct(
        public int $status,
        public string $body,
    ) {
    }

    public function isOk(): bool
    {
        return $this->status === 200;
    }
}
