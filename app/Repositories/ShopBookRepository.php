<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\MatchMethod;
use App\Enums\MatchStatus;
use App\Models\BookIsbn;
use App\Models\ShopBook;
use App\Support\UrlUtils;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

final class ShopBookRepository
{
    public function findBySku(int $shopId, string $sku): ?ShopBook
    {
        return ShopBook::where('shop_id', $shopId)->where('sku', $sku)->first();
    }

    public function findByUrl(int $shopId, string $normalizedUrl): ?ShopBook
    {
        return ShopBook::where('shop_id', $shopId)->where('url', $normalizedUrl)->first();
    }

    public function save(ShopBook $shopBook): void
    {
        $shopBook->save();
    }

    public function canonicalOwnsIsbn(int $bookId, string $isbn): bool
    {
        return BookIsbn::where('book_id', $bookId)->where('isbn', $isbn)->exists();
    }

    public function unlinkCanonical(ShopBook $shopBook): void
    {
        ShopBook::whereKey($shopBook->getKey())->update([
            'book_id' => null,
        ]);
    }

    public function linkCanonical(ShopBook $shopBook, int $bookId): void
    {
        ShopBook::whereKey($shopBook->getKey())->update([
            'book_id' => $bookId,
            'match_status' => MatchStatus::Matched->value,
            'match_method' => MatchMethod::Manual->value,
        ]);
    }

    /**
     * A listing by its own URL, or by any discovered URL that is an alias of it.
     */
    public function findByAnyUrl(string $url): ?ShopBook
    {
        $normalized = UrlUtils::normalize($url);

        return ShopBook::where('url', $normalized)->first()
            ?? ShopBook::whereIn('id', DB::table('discovered_urls')
                ->select('shop_book_id')
                ->where('normalized_url', $normalized)
                ->whereNotNull('shop_book_id'))->first();
    }

    public function delist(int $id): void
    {
        ShopBook::whereKey($id)
            ->where('is_active', true)
            ->update([
                'is_active' => false,
                'inactive_since' => Date::now('UTC'),
            ]);
    }

    /**
     * A book row keyed by a URL the shop now declares an alias of $keepId's page.
     */
    public function delistAliases(int $shopId, string $aliasUrl, int $keepId): int
    {
        return ShopBook::where('shop_id', $shopId)
            ->where('url', UrlUtils::normalize($aliasUrl))
            ->where('id', '!=', $keepId)
            ->where('is_active', true)
            ->update([
                'is_active' => false,
                'inactive_since' => Date::now('UTC'),
            ]);
    }
}
