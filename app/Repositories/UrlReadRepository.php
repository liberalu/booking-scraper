<?php

declare(strict_types=1);

namespace App\Repositories;

use App\DTO\ReadModel\Page;
use App\DTO\ReadModel\UrlList;
use App\DTO\ReadModel\UrlStats;
use App\DTO\Request\UrlQueryInput;
use App\Models\DiscoveredUrl;
use App\Support\SortDirection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

final readonly class UrlReadRepository
{
    private const string ALL_TYPES = 'all';
    private const string IS_BOOK = 'book';
    private const string IS_NOT_BOOK = 'not_book';

    public function __construct(
        private ShopRepository $shops,
    ) {
    }

    public function index(UrlQueryInput $input): UrlList
    {
        $shopId = $this->shops->filterId($input->shop);
        $query = DiscoveredUrl::query()
            ->select('discovered_urls.*')
            ->leftJoin('url_classifications', 'url_classifications.discovered_url_id', '=', 'discovered_urls.id')
            ->leftJoin('shop_books', 'shop_books.id', '=', 'discovered_urls.shop_book_id');
        $this->applyFilters($query, $input, $shopId);
        $total = $query->count();
        $direction = SortDirection::fromInput($input->sortOrder);
        $urls = $query
            ->with(['shop', 'shopBook', 'classification'])
            ->orderByRaw($this->orderExpression($input->sortBy, $direction))
            ->orderBy('discovered_urls.id', $direction->value)
            ->forPage($input->page, $input->perPage)
            ->get();

        return new UrlList(
            new Page(array_values($urls->all()), $total, $input->page, $input->perPage),
            $this->stats($shopId),
        );
    }

    /**
     * @param Builder<DiscoveredUrl> $query
     */
    private function applyFilters(Builder $query, UrlQueryInput $input, ?int $shopId): void
    {
        if ($shopId !== null) {
            $query->where('discovered_urls.shop_id', $shopId);
        }
        if ($input->urlType !== '' && $input->urlType !== self::ALL_TYPES) {
            $query->where('discovered_urls.url_type', $input->urlType);
        }
        if ($input->search !== '') {
            $query->where('discovered_urls.url', 'ilike', "%{$input->search}%");
        }
        if ($input->isBook === self::IS_BOOK) {
            $query->where(static fn (Builder $nested): Builder => $nested
                ->where('url_classifications.is_book_product', true)
                ->orWhereNotNull('discovered_urls.shop_book_id'));
        } elseif ($input->isBook === self::IS_NOT_BOOK) {
            $query->where('url_classifications.is_book_product', false);
        }
        if ($input->failing) {
            $query->where('discovered_urls.fail_count', '>=', DiscoveredUrl::FAILING_THRESHOLD);
        }
        if ($input->hasBook) {
            $query->whereNotNull('discovered_urls.shop_book_id');
        }
    }

    private function stats(?int $shopId): UrlStats
    {
        $urls = static fn (): Builder => DiscoveredUrl::query()->when(
            $shopId !== null,
            static fn (Builder $query): Builder => $query->where('discovered_urls.shop_id', $shopId),
        );

        return new UrlStats(
            total: $urls()->count(),
            inShopBooks: $urls()->join('shop_books', static function (JoinClause $join): void {
                $join->on('shop_books.shop_id', '=', 'discovered_urls.shop_id')
                    ->on('shop_books.url', '=', 'discovered_urls.url');
            })->count(),
            failing: $urls()->where('fail_count', '>=', DiscoveredUrl::FAILING_THRESHOLD)->count(),
        );
    }

    /**
     * @return literal-string
     */
    private function orderExpression(string $sortBy, SortDirection $direction): string
    {
        if ($direction === SortDirection::Asc) {
            return match ($sortBy) {
                'url' => 'discovered_urls.url asc nulls last',
                'fails' => 'discovered_urls.fail_count asc nulls last',
                'score' => 'url_classifications.book_score asc nulls last',
                'book' => 'shop_books.title asc nulls last',
                default => 'discovered_urls.first_seen_at asc nulls last',
            };
        }

        return match ($sortBy) {
            'url' => 'discovered_urls.url desc nulls last',
            'fails' => 'discovered_urls.fail_count desc nulls last',
            'score' => 'url_classifications.book_score desc nulls last',
            'book' => 'shop_books.title desc nulls last',
            default => 'discovered_urls.first_seen_at desc nulls last',
        };
    }
}
