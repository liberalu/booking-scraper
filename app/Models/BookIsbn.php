<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $book_id
 * @property string $isbn
 * @property string $isbn_type
 */
#[Fillable(['book_id', 'isbn', 'isbn_type'])]
#[Table(name: 'book_isbns')]
#[WithoutTimestamps]
final class BookIsbn extends Model
{
}
