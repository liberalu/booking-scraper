<?php

declare(strict_types=1);

namespace App\Models;

use App\Discovery\UrlType;
use App\Models\Concerns\HasSqlAlchemyDefaults;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Override;

/**
 * @property int $id
 * @property int $shop_id
 * @property string $url
 * @property string $normalized_url
 * @property string $url_type
 * @property string|null $source
 * @property int $fail_count
 * @property int|null $last_http_status
 * @property Carbon|null $last_checked_at
 * @property Carbon $first_seen_at
 * @property Carbon $last_seen_at
 * @property int|null $shop_book_id
 * @property int|null $last_seen_run_id
 * @property-read Shop $shop
 * @property-read ShopBook|null $shopBook
 * @property-read UrlClassification|null $classification
 */
#[Fillable([
    'shop_id', 'url', 'normalized_url', 'source', 'url_type',
    'fail_count', 'last_http_status', 'last_checked_at',
    'first_seen_at', 'last_seen_at', 'last_seen_run_id', 'shop_book_id',
])]
#[Table(name: 'discovered_urls')]
#[WithoutTimestamps]
final class DiscoveredUrl extends Model
{
    use HasSqlAlchemyDefaults;

    /**
     * Statuses that mean the page is gone, as opposed to a transient failure.
     */
    public const array GONE_STATUSES = [404, 410];

    /**
     * Failures in a row after which the dashboard shows the URL as failing.
     */
    public const int FAILING_THRESHOLD = 3;

    public const array TIMESTAMP_DEFAULTS = ['first_seen_at', 'last_seen_at'];

    #[Override]
    protected $attributes = [
        'fail_count' => 0,
        'url_type' => UrlType::Unknown->value,
    ];

    public function isFailing(): bool
    {
        return $this->fail_count >= self::FAILING_THRESHOLD;
    }

    /**
     * @return BelongsTo<Shop, $this>
     */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }

    /**
     * @return BelongsTo<ShopBook, $this>
     */
    public function shopBook(): BelongsTo
    {
        return $this->belongsTo(ShopBook::class, 'shop_book_id');
    }

    /**
     * @return HasOne<UrlClassification, $this>
     */
    public function classification(): HasOne
    {
        return $this->hasOne(UrlClassification::class, 'discovered_url_id');
    }

    protected function casts(): array
    {
        return [
            'fail_count' => 'integer',
            'last_http_status' => 'integer',
            'last_checked_at' => 'datetime',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }
}
