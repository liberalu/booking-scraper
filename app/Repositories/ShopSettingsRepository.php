<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

final class ShopSettingsRepository
{
    /**
     * @return array<string, string>
     */
    public function forShop(string $shop): array
    {
        $rows = DB::table('shop_settings')
            ->join('shops', 'shops.id', '=', 'shop_settings.shop_id')
            ->where('shops.name', $shop)
            ->get(['shop_settings.key', 'shop_settings.value']);

        $resolved = [];
        foreach ($rows as $row) {
            $setting = DatabaseRow::from($row);
            $resolved[$setting->string('key')] = $setting->string('value');
        }

        return $resolved;
    }
}
