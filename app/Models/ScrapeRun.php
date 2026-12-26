<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RunStatus;
use App\Models\Concerns\HasSqlAlchemyDefaults;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Override;

/**
 * @property int $id
 * @property int $shop_id
 * @property string $phase
 * @property string $status
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $last_heartbeat
 * @property int|null $urls_total
 * @property int $urls_processed
 * @property int $items_added
 * @property int $items_updated
 * @property int $errors_4xx
 * @property int $errors_5xx
 * @property int $error_count
 * @property string|null $close_reason
 * @property bool $resumable_after_failure
 * @property int|null $pid
 * @property Shop $shop
 */
#[Fillable([
    'shop_id', 'phase', 'status', 'started_at', 'finished_at',
    'urls_total', 'urls_processed', 'items_added', 'items_updated',
    'errors_4xx', 'errors_5xx', 'error_count', 'last_heartbeat',
    'pid', 'close_reason', 'resumable_after_failure',
])]
#[Table(name: 'scrape_runs')]
#[WithoutTimestamps]
final class ScrapeRun extends Model
{
    use HasSqlAlchemyDefaults;

    public const array TIMESTAMP_DEFAULTS = ['started_at'];

    #[Override]
    protected $attributes = [
        'urls_processed' => 0,
        'items_added' => 0,
        'items_updated' => 0,
        'errors_4xx' => 0,
        'errors_5xx' => 0,
        'error_count' => 0,
        'resumable_after_failure' => false,
    ];

    public function isCompleted(): bool
    {
        return $this->status === RunStatus::Completed->value;
    }

    public function durationSeconds(): ?float
    {
        return $this->started_at !== null && $this->finished_at !== null
            ? $this->started_at->diffInSeconds($this->finished_at, true)
            : null;
    }

    /**
     * @return BelongsTo<Shop, $this>
     */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }

    /**
     * @return HasMany<ScrapeRunEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(ScrapeRunEvent::class, 'run_id');
    }

    /**
     * @return HasMany<ScrapeUrlItem, $this>
     */
    public function urlItems(): HasMany
    {
        return $this->hasMany(ScrapeUrlItem::class, 'run_id');
    }

    /**
     * @return HasMany<ValidationIssue, $this>
     */
    public function issues(): HasMany
    {
        return $this->hasMany(ValidationIssue::class, 'last_seen_run_id');
    }

    /**
     * @return HasMany<ShopBook, $this>
     */
    public function createdBooks(): HasMany
    {
        return $this->hasMany(ShopBook::class, 'created_run_id');
    }

    /**
     * @return HasMany<ShopBookChange, $this>
     */
    public function bookChanges(): HasMany
    {
        return $this->hasMany(ShopBookChange::class, 'scrape_run_id');
    }

    protected function casts(): array
    {
        return [
            'urls_total' => 'integer',
            'urls_processed' => 'integer',
            'items_added' => 'integer',
            'items_updated' => 'integer',
            'errors_4xx' => 'integer',
            'errors_5xx' => 'integer',
            'error_count' => 'integer',
            'pid' => 'integer',
            'resumable_after_failure' => 'boolean',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'last_heartbeat' => 'datetime',
        ];
    }
}
