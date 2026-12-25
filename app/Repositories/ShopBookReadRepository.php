<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Discovery\UrlType;
use App\DTO\ReadModel\Page;
use App\DTO\ReadModel\ShopBookKpis;
use App\DTO\Request\ShopBookQueryInput;
use App\Models\DiscoveredUrl;
use App\Models\Price;
use App\Models\ScrapeRun;
use App\Models\ShopBook;
use App\Models\ShopBookChange;
use App\Models\ValidationIssue;
use App\Support\SortDirection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final readonly class ShopBookReadRepository
{
    private const string DEFAULT_SORT = 'last_seen_at';
    private const array SORT_COLUMNS = [
        'id', 'title', 'author', 'isbn', 'type', 'price', 'year',
        'is_active', 'inactive_since', self::DEFAULT_SORT,
    ];
    private const array FILTERABLE_MISSING_FIELDS = ['author', 'isbn', 'year', 'publisher', 'format'];
    private const string ALL = 'all';
    private const string FORMAT_NONE = 'none';
    private const string MISSING_ANY = 'any';
    private const string ACTIVE = 'true';
    private const string INACTIVE = 'false';
    private const string LINKED = 'linked';
    private const string NOT_LINKED = 'not_linked';

    public function __construct(
        private ShopRepository $shops,
    ) {
    }

    /**
     * @return Page<ShopBook>
     */
    public function page(ShopBookQueryInput $input): Page
    {
        $query = ShopBook::with('shop');
        $this->applyFilters($query, $input);
        $total = $query->count();
        $direction = SortDirection::fromInput($input->sortOrder)->value;
        $books = $query
            ->orderBy(in_array($input->sortBy, self::SORT_COLUMNS, true) ? $input->sortBy : self::DEFAULT_SORT, $direction)
            ->orderBy('id', $direction)
            ->forPage($input->page, $input->perPage)
            ->get();

        return new Page(array_values($books->all()), $total, $input->page, $input->perPage);
    }

    public function kpis(): ShopBookKpis
    {
        return new ShopBookKpis(
            total: ShopBook::query()->count(),
            active: ShopBook::where('is_active', true)->count(),
            missingIsbn: ShopBook::whereNull('isbn')->count(),
            missingPrice: ShopBook::whereNull('price')->count(),
            unreachable: $this->whereUnreachable(ShopBook::query())->count(),
        );
    }

    /**
     * @return list<ValidationIssue>
     */
    public function issues(ShopBook $book): array
    {
        return array_values(ValidationIssue::where('shop_book_id', $book->id)
            ->orderBy('lifecycle_state')
            ->orderByDesc('id')
            ->get()
            ->all());
    }

    /**
     * @return list<Price>
     */
    public function prices(ShopBook $book): array
    {
        return array_values($book->prices()->oldest('scraped_at')->get()->all());
    }

    /**
     * @return list<ShopBookChange>
     */
    public function changes(ShopBook $book, int $limit): array
    {
        return array_values($book->fieldChanges()->latest('changed_at')->limit($limit)->get()->all());
    }

    /**
     * @return array<string, string|null>
     */
    public function attributes(ShopBook $book): array
    {
        $attributes = [];
        foreach (DB::table('shop_book_attributes')->where('shop_book_id', $book->id)->orderBy('key')->get() as $raw) {
            $row = DatabaseRow::from($raw);
            $attributes[$row->string('key')] = $row->nullableString('value');
        }

        return $attributes;
    }

    public function url(ShopBook $book): ?DiscoveredUrl
    {
        return DiscoveredUrl::with('classification')->where('shop_book_id', $book->id)->first();
    }

    public function countUrls(ShopBook $book): int
    {
        return DiscoveredUrl::where('shop_book_id', $book->id)->count();
    }

    /**
     * @param  list<int>  $ids
     * @return list<ScrapeRun> newest first
     */
    public function runs(array $ids, int $limit): array
    {
        return array_values(ScrapeRun::with('shop')->whereIn('id', $ids)->latest('started_at')->limit($limit)->get()->all());
    }

    /**
     * @param Builder<ShopBook> $query
     */
    private function applyFilters(Builder $query, ShopBookQueryInput $input): void
    {
        $shopId = $this->shops->filterId($input->shop);
        if ($shopId !== null) {
            $query->where('shop_id', $shopId);
        }
        if ($input->search !== '') {
            $like = "%{$input->search}%";
            $query->where(static fn (Builder $nested): Builder => $nested
                ->where('title', 'ilike', $like)
                ->orWhere('author', 'ilike', $like)
                ->orWhere('isbn', 'ilike', $like));
        }
        if ($input->category !== '') {
            $query->whereRaw('? = any(categories)', [$input->category]);
        }
        if ($input->type !== '' && $input->type !== self::ALL) {
            $query->where('type', $input->type);
        }
        if ($input->format === self::FORMAT_NONE) {
            $query->whereNull('format');
        } elseif ($input->format !== '' && $input->format !== self::ALL) {
            $query->where('format', $input->format);
        }
        if ($input->missingField === self::MISSING_ANY) {
            $query->where(static function (Builder $nested): void {
                foreach (self::FILTERABLE_MISSING_FIELDS as $field) {
                    $nested->orWhereNull($field);
                }
            });
        } elseif (in_array($input->missingField, self::FILTERABLE_MISSING_FIELDS, true)) {
            $query->whereNull($input->missingField);
        }
        if (in_array($input->active, [self::ACTIVE, self::INACTIVE], true)) {
            $query->where('is_active', $input->active === self::ACTIVE);
        }
        if ($input->hasIsbn) {
            $query->whereNotNull('isbn');
        }
        if ($input->linked === self::LINKED) {
            $query->whereNotNull('book_id');
        } elseif ($input->linked === self::NOT_LINKED) {
            $query->whereNull('book_id');
        }
        if ($input->urlUnreachable) {
            $this->whereUnreachable($query);
        }
    }

    /**
     * @param  Builder<ShopBook>  $query
     * @return Builder<ShopBook>
     */
    private function whereUnreachable(Builder $query): Builder
    {
        return $query->whereIn('id', DiscoveredUrl::query()
            ->select('shop_book_id')
            ->whereNotNull('shop_book_id')
            ->where('url_type', UrlType::Unreachable->value));
    }
}
