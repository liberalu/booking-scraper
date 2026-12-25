<?php

declare(strict_types=1);

namespace App\Queries\Api;

use App\DTO\Request\ShopBookQueryInput;
use App\Models\ShopBook;
use App\Repositories\ShopBookReadRepository;
use App\Services\Shops\ShopBookReadService;
use App\Support\BookPresenter;

final readonly class ShopBooksQuery
{
    public function __construct(
        private ShopBookReadRepository $books,
        private ShopBookReadService $details,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function index(ShopBookQueryInput $input): array
    {
        $page = $this->books->page($input);

        return [
            'books' => array_map(BookPresenter::toArray(...), $page->items),
            ...$page->meta(),
            'kpis' => $this->books->kpis()->toArray(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(ShopBook $book): array
    {
        return $this->details->show($book)->toArray();
    }
}
