<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasSqlAlchemyDefaults;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $shop_book_id
 * @property numeric-string $price
 * @property bool $in_stock
 * @property Carbon $scraped_at
 */
#[Fillable([
    'shop_book_id', 'price', 'price_original', 'in_stock',
    'scraped_at', 'scrape_run_id',
])]
#[Guarded(['discount_pct'])]
#[Table(name: 'prices')]
#[WithoutTimestamps]
final class Price extends Model
{
    use HasSqlAlchemyDefaults;

    public const array TIMESTAMP_DEFAULTS = ['scraped_at'];

    /**
     * @return BelongsTo<ShopBook, $this>
     */
    public function shopBook(): BelongsTo
    {
        return $this->belongsTo(ShopBook::class, 'shop_book_id');
    }

    protected function casts(): array
    {
        return [
            'in_stock' => 'boolean',
            'scraped_at' => 'datetime',
        ];
    }
}
