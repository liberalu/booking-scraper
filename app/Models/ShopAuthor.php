<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasSqlAlchemyDefaults;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'normalized_name', 'created_at', 'canonical_author_id'])]
#[Table(name: 'shop_authors')]
#[WithoutTimestamps]
final class ShopAuthor extends Model
{
    use HasSqlAlchemyDefaults;

    public const array TIMESTAMP_DEFAULTS = ['created_at'];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }
}
