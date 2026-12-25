<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\PostgresTextArray;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $data_source
 * @property string|null $libis_code
 * @property string $title
 * @property string|null $title_full
 * @property int|null $year
 * @property int|null $publisher_id
 * @property int|null $series_id
 * @property string|null $release_place
 * @property string|null $type
 * @property string|null $format
 * @property int|null $pages
 * @property string|null $duration
 * @property string|null $dimensions
 * @property string|null $language
 * @property list<string>|null $languages
 * @property list<string>|null $translated_from
 * @property string|null $description
 * @property string|null $cover_url
 * @property list<string>|null $udc_codes
 * @property list<string>|null $subjects
 * @property string|null $audience
 * @property string|null $source_url
 * @property string|null $edition
 * @property string|null $work_code
 * @property string|null $work_title
 * @property-read Collection<int, BookIsbn> $isbns
 */
#[Table(name: 'books')]
#[WithoutTimestamps]
final class Book extends Model
{
    /**
     * @return HasMany<BookIsbn, $this>
     */
    public function isbns(): HasMany
    {
        return $this->hasMany(BookIsbn::class, 'book_id');
    }

    /**
     * @return HasMany<ShopBook, $this>
     */
    public function shopBooks(): HasMany
    {
        return $this->hasMany(ShopBook::class, 'book_id');
    }

    protected function casts(): array
    {
        return [
            'languages' => PostgresTextArray::NULLABLE,
            'translated_from' => PostgresTextArray::NULLABLE,
            'udc_codes' => PostgresTextArray::NULLABLE,
            'subjects' => PostgresTextArray::NULLABLE,
        ];
    }
}
