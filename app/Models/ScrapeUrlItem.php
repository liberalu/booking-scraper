<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasSqlAlchemyDefaults;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $run_id
 * @property int|null $discovered_url_id
 * @property string $url
 * @property string|null $url_type
 * @property string $status
 * @property Carbon|null $claimed_at
 * @property Carbon|null $done_at
 * @property int|null $http_status
 * @property float|null $request_delay_s
 * @property string|null $delay_source
 * @property int $retry_count
 * @property int $attempts
 * @property int|null $response_bytes
 * @property-read ScrapeRun $run
 */
#[Fillable([
    'run_id', 'shop_id', 'discovered_url_id', 'url', 'url_type',
    'status', 'created_at', 'claimed_at', 'done_at', 'http_status',
    'request_delay_s', 'delay_source', 'retry_count', 'attempts',
    'response_bytes',
])]
#[Table(name: 'scrape_url_items')]
#[WithoutTimestamps]
final class ScrapeUrlItem extends Model
{
    use HasSqlAlchemyDefaults;

    public const array TIMESTAMP_DEFAULTS = ['created_at'];

    /**
     * @return BelongsTo<ScrapeRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(ScrapeRun::class, 'run_id');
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
            'http_status' => 'integer',
            'retry_count' => 'integer',
            'attempts' => 'integer',
            'response_bytes' => 'integer',
            'request_delay_s' => 'float',
            'created_at' => 'datetime',
            'claimed_at' => 'datetime',
            'done_at' => 'datetime',
        ];
    }
}
