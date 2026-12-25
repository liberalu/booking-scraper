<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Support\Queries;

/**
 * @template-covariant T
 */
final readonly class Page
{
    /**
     * @param list<T> $items
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $page,
        public int $perPage,
    ) {
    }

    /**
     * @return array{total: int, page: int, per_page: int, pages: int}
     */
    public function meta(): array
    {
        return [
            'total' => $this->total,
            'page' => $this->page,
            'per_page' => $this->perPage,
            'pages' => Queries::pageCount($this->total, $this->perPage),
        ];
    }
}
