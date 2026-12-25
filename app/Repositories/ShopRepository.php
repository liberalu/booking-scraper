<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Shop;
use Illuminate\Support\Facades\DB;

final class ShopRepository
{
    private const string ALL_SHOPS = 'all';

    /**
     * Matches no row, so an unknown shop lists nothing instead of everything.
     */
    private const int UNKNOWN_SHOP_ID = -1;

    /**
     * The id to filter a list by; null when every shop is wanted.
     */
    public function filterId(string $name): ?int
    {
        return $name === '' || $name === self::ALL_SHOPS
            ? null
            : Shop::where('name', $name)->first()->id ?? self::UNKNOWN_SHOP_ID;
    }

    /**
     * @return list<Shop> each with its latest run
     */
    public function allByName(): array
    {
        return array_values(Shop::with('latestScrapeRun')->get()->sortBy('name')->all());
    }

    /**
     * @return array<string, string>
     */
    public function settings(Shop $shop): array
    {
        $settings = [];
        foreach (DB::table('shop_settings')->where('shop_id', $shop->id)->get(['key', 'value']) as $raw) {
            $row = DatabaseRow::from($raw);
            $settings[$row->string('key')] = $row->string('value');
        }

        return $settings;
    }

    public function byName(string $name): Shop
    {
        return Shop::where('name', $name)->firstOrFail();
    }
}
