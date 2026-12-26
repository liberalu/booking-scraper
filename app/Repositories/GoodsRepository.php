<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Books\BookClassifier;
use App\Books\ShopBookType;
use App\Discovery\UrlType;
use App\Models\DiscoveredUrl;
use App\Models\ShopBook;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/**
 * Listings stored before the classifier knew they are goods, not books.
 */
final class GoodsRepository
{
    private const int UPDATE_BATCH = 500;

    /**
     * @return list<ShopBook> with their shop
     */
    public function active(): array
    {
        return array_values(ShopBook::where('is_active', true)
            ->select(['id', 'shop_id', 'url', 'title', 'isbn', 'categories'])
            ->with('shop')
            ->lazyById()
            ->filter(static fn (ShopBook $listing): bool => BookClassifier::isGoods($listing->attributesToArray()))
            ->all());
    }

    /**
     * Their URLs stop being product pages, so no scan brings them back. The price history stays.
     *
     * @param list<ShopBook> $listings
     */
    public function hide(array $listings): void
    {
        foreach (array_chunk($listings, self::UPDATE_BATCH) as $chunk) {
            $ids = array_map(static fn (ShopBook $listing): int => $listing->id, $chunk);
            DB::transaction(static function () use ($ids): void {
                DiscoveredUrl::whereIn('shop_book_id', $ids)->update([
                    'url_type' => UrlType::NonProduct->value,
                ]);
                ShopBook::whereIn('id', $ids)->update([
                    'type' => ShopBookType::NonBook->value,
                    'is_active' => false,
                    'inactive_since' => Date::now('UTC'),
                ]);
            });
        }
    }
}
