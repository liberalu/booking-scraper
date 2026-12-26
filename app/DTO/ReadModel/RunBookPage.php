<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Enums\RunBookChange;
use App\Models\ShopBook;
use App\Models\ShopBookChange;
use App\Support\BookPresenter;
use App\Support\Queries;

final readonly class RunBookPage
{
    /**
     * @param list<ShopBook> $books
     */
    public function __construct(
        public RunBookChange $change,
        public array $books,
        public int $total,
        public int $page,
        public int $perPage,
    ) {
    }

    /**
     * @return array{books: list<array<string, bool|float|int|string|null>>, total: int, page: int, pages: int}
     */
    public function toArray(): array
    {
        return [
            'books' => array_map($this->book(...), $this->books),
            'total' => $this->total,
            'page' => $this->page,
            'pages' => Queries::pageCount($this->total, $this->perPage),
        ];
    }

    /**
     * @return array<string, bool|float|int|string|null>
     */
    private function book(ShopBook $book): array
    {
        $presented = BookPresenter::toArray($book);
        if ($this->change === RunBookChange::Updated) {
            $presented['changed_fields'] = $book->fieldChanges
                ->map(static fn (ShopBookChange $change): string => $change->field)
                ->unique()
                ->implode(', ');
        }

        return $presented;
    }
}
