<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $book_score
 * @property bool $is_book_product
 * @property list<array<string, mixed>> $reasons
 * @property Carbon $classified_at
 */
#[Table(name: 'url_classifications')]
#[WithoutTimestamps]
final class UrlClassification extends Model
{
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
            'book_score' => 'integer',
            'is_book_product' => 'boolean',
            'reasons' => 'array',
            'classified_at' => 'datetime',
        ];
    }
}
