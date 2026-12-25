<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $last_seen_run_id
 * @property int|null $shop_book_id
 * @property int|null $discovered_url_id
 * @property string $url
 * @property string $field
 * @property string $issue
 * @property string|null $raw_value
 * @property string $lifecycle_state
 * @property Carbon|null $acknowledged_at
 * @property-read ScrapeRun $lastSeenRun
 * @property-read ShopBook|null $shopBook
 * @property-read DiscoveredUrl|null $discoveredUrl
 */
#[Table(name: 'validation_issues')]
#[WithoutTimestamps]
final class ValidationIssue extends Model
{
    public const string ISSUE_SCRAPE_RUN_FAILED = 'scrape_run_failed';
    public const string ISSUE_ISBN_DRIFT = 'match_isbn_drift';

    /**
     * Stands between the shop's ISBN and the book's in the raw value of an ISBN drift.
     */
    public const string ISBN_DRIFT_SEPARATOR = ' vs ';

    /**
     * @return BelongsTo<ScrapeRun, $this>
     */
    public function lastSeenRun(): BelongsTo
    {
        return $this->belongsTo(ScrapeRun::class, 'last_seen_run_id');
    }

    /**
     * @return BelongsTo<ShopBook, $this>
     */
    public function shopBook(): BelongsTo
    {
        return $this->belongsTo(ShopBook::class, 'shop_book_id');
    }

    /**
     * @return BelongsTo<DiscoveredUrl, $this>
     */
    public function discoveredUrl(): BelongsTo
    {
        return $this->belongsTo(DiscoveredUrl::class, 'discovered_url_id');
    }

    protected function casts(): array
    {
        return [
            'acknowledged_at' => 'datetime',
        ];
    }
}
