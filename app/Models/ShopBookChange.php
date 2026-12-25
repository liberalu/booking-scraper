<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $shop_book_id
 * @property int|null $scrape_run_id
 * @property string $field
 * @property string|null $old_value
 * @property string|null $new_value
 * @property Carbon $changed_at
 */
#[Table(name: 'shop_book_changes')]
#[WithoutTimestamps]
final class ShopBookChange extends Model
{
    protected function casts(): array
    {
        return [
            'changed_at' => 'datetime',
        ];
    }
}
