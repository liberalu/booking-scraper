<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $run_id
 * @property string $event_type
 * @property Carbon $created_at
 * @property string|null $actor
 * @property array<mixed>|null $payload
 */
#[Table(name: 'scrape_run_events')]
#[WithoutTimestamps]
final class ScrapeRunEvent extends Model
{
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'payload' => 'array',
        ];
    }
}
