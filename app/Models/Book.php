<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\PostgresTextArray;
use App\Enums\ShopBookCondition;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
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
 * @property string|null $original_title
 * @property string|null $binding
 * @property-read Collection<int, BookIsbn> $isbns
 * @property-read Collection<int, Author> $authors
 * @property-read Publisher|null $publisher
 * @property-read int|null $shop_books_count when loaded with loadCount()
 * @property-read numeric-string|null $new_copies_min_price when loaded with loadMin()
 * @property-read numeric-string|null $new_copies_max_price when loaded with loadMax()
 */
#[Table(name: 'books')]
#[WithoutTimestamps]
final class Book extends Model
{
    private const string AUTHOR_ROLE = 'author';

    /**
     * @return HasMany<BookIsbn, $this>
     */
    public function isbns(): HasMany
    {
        return $this->hasMany(BookIsbn::class, 'book_id');
    }

    /**
     * Those credited as authors, in the order of the title page; not translators, editors and the like.
     *
     * @return BelongsToMany<Author, $this>
     */
    public function authors(): BelongsToMany
    {
        return $this->belongsToMany(Author::class, 'book_authors', 'book_id', 'author_id')
            ->wherePivot('role', self::AUTHOR_ROLE)
            ->orderByPivot('position');
    }

    /**
     * @return BelongsTo<Publisher, $this>
     */
    public function publisher(): BelongsTo
    {
        return $this->belongsTo(Publisher::class, 'publisher_id');
    }

    /**
     * @return HasMany<ShopBook, $this>
     */
    public function shopBooks(): HasMany
    {
        return $this->hasMany(ShopBook::class, 'book_id');
    }

    /**
     * Without the damaged copies, whose price is not the book's.
     *
     * @return HasMany<ShopBook, $this>
     */
    public function newCopies(): HasMany
    {
        return $this->shopBooks()->where('condition', ShopBookCondition::New->value);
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
