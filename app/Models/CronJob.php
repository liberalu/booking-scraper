<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RunPhase;
use App\Models\Concerns\HasSqlAlchemyDefaults;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $shop_id
 * @property int|null $chain_to_job_id
 * @property string $phase
 * @property string|null $strategy
 * @property bool $enabled
 * @property string $cron_expression
 * @property Carbon|null $last_run_at
 * @property string|null $args
 * @property Shop $shop
 * @property CronJob|null $chainTo
 */
#[Table(name: 'cron_jobs')]
#[WithoutTimestamps]
final class CronJob extends Model
{
    use HasSqlAlchemyDefaults;

    public const array TIMESTAMP_DEFAULTS = ['created_at'];

    /**
     * @return BelongsTo<Shop, $this>
     */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }

    /**
     * @return BelongsTo<CronJob, $this>
     */
    public function chainTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'chain_to_job_id');
    }

    /**
     * The shop must be loaded.
     */
    public function label(): string
    {
        return sprintf('%s.%s.%s', $this->shop->name, $this->phase, $this->strategy ?? 'default');
    }

    /**
     * What to pass as --strategy: scan rows carry 'delta' as a label, not a strategy.
     */
    public function launchStrategy(): string
    {
        return $this->phase === RunPhase::Discover->value ? ($this->strategy ?? '') : '';
    }

    public function runPhase(): string
    {
        if ($this->phase === RunPhase::Scan->value) {
            return RunPhase::Scan->value;
        }
        if ($this->phase === RunPhase::Discover->value && $this->strategy !== null && $this->strategy !== '') {
            return RunPhase::DISCOVER_PREFIX . $this->strategy;
        }

        return $this->phase;
    }

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'last_run_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
