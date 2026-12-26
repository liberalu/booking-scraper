<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\PostgresTextArray;
use App\Enums\MatchStatus;
use App\Enums\ShopBookCondition;
use App\Models\Concerns\HasSqlAlchemyDefaults;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Override;

/**
 * @property int $id
 * @property int $shop_id
 * @property string $url
 * @property string $title
 * @property string|null $author
 * @property string|null $isbn
 * @property string|null $sku
 * @property string|null $publisher
 * @property int|null $year
 * @property string|null $format
 * @property string $type
 * @property string $condition
 * @property string|null $description
 * @property string|null $image_url
 * @property list<string>|null $categories
 * @property numeric-string|null $price
 * @property numeric-string|null $price_original
 * @property bool $in_stock
 * @property bool $is_active
 * @property Carbon|null $planned_availability_date
 * @property-write Carbon|string|null $planned_availability_date
 * @property numeric-string|null $rating
 * @property int|null $review_count
 * @property int|null $book_id
 * @property int|null $last_run_id
 * @property int|null $created_run_id
 * @property string|null $last_run_action
 * @property string $match_status
 * @property string|null $match_method
 * @property Carbon $first_seen_at
 * @property Carbon $last_seen_at
 * @property Carbon|null $inactive_since
 * @property Shop $shop
 * @property-read Book|null $book
 * @property-read Collection<int, DiscoveredUrl> $discoveredUrls
 * @property Collection<int, ShopBookChange> $fieldChanges
 */
#[Fillable([
    'shop_id', 'url', 'title', 'author', 'sku', 'isbn', 'publisher',
    'year', 'format', 'type', 'description', 'image_url', 'categories',
    'price', 'price_original', 'in_stock', 'planned_availability_date',
    'rating', 'review_count', 'last_run_id', 'last_run_action',
    'created_run_id', 'is_active', 'inactive_since',
    'first_seen_at', 'last_seen_at',
])]
#[Table(name: 'shop_books')]
#[WithoutTimestamps]
final class ShopBook extends Model
{
    use HasSqlAlchemyDefaults;

    public const array TIMESTAMP_DEFAULTS = ['first_seen_at', 'last_seen_at'];

    #[Override]
    protected $attributes = [
        'in_stock' => true,
        'is_active' => true,
        'match_status' => MatchStatus::Unmatched->value,
        'type' => 'book',
        'condition' => ShopBookCondition::New->value,
    ];

    /**
     * @return BelongsTo<Shop, $this>
     */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }

    /**
     * @return BelongsTo<Book, $this>
     */
    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class, 'book_id');
    }

    /**
     * @return HasMany<DiscoveredUrl, $this>
     */
    public function discoveredUrls(): HasMany
    {
        return $this->hasMany(DiscoveredUrl::class, 'shop_book_id');
    }

    /**
     * @return HasMany<Price, $this>
     */
    public function prices(): HasMany
    {
        return $this->hasMany(Price::class, 'shop_book_id');
    }

    /**
     * @return HasMany<ShopBookChange, $this>
     */
    public function fieldChanges(): HasMany
    {
        return $this->hasMany(ShopBookChange::class, 'shop_book_id');
    }

    protected function casts(): array
    {
        return [
            'categories' => PostgresTextArray::class,
            'year' => 'integer',
            'review_count' => 'integer',
            'in_stock' => 'boolean',
            'is_active' => 'boolean',
            'planned_availability_date' => 'date',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'inactive_since' => 'datetime',
        ];
    }
}
