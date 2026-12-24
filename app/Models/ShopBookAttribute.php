<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $shop_book_id
 * @property string $key
 * @property mixed $value
 */
#[Fillable(['shop_book_id', 'key', 'value'])]
#[Table(name: 'shop_book_attributes')]
#[WithoutTimestamps]
final class ShopBookAttribute extends Model
{
}
