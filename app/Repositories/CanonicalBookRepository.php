<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Casts\PostgresTextArray;
use App\DTO\CanonicalAuthor;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookIsbn;
use App\Models\ShopBook;
use App\Support\Isbn;
use Closure;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

final class CanonicalBookRepository
{
    /**
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    public function transaction(Closure $operation): mixed
    {
        return DB::transaction(static fn (): mixed => $operation());
    }

    public function get(int $id): Book
    {
        return Book::findOrFail($id);
    }

    /**
     * @param list<int|string> $isbns
     */
    public function idByIsbns(array $isbns): ?int
    {
        return $this->id(DB::table('books')
            ->join('book_isbns', 'book_isbns.book_id', '=', 'books.id')
            ->whereIn('book_isbns.isbn', $isbns)
            ->value('books.id'));
    }

    /**
     * @param  list<int|string> $isbns
     * @return list<string>
     */
    public function isbnsOfOtherLibraryRecords(int $bookId, array $isbns): array
    {
        return [...BookIsbn::whereIn('isbn', $isbns)
            ->where('book_id', '!=', $bookId)
            ->whereIn('book_id', Book::whereNotNull('libis_code')->select('id'))
            ->get()
            ->map(static fn (BookIsbn $row): string => $row->isbn)];
    }

    public function idByLibisCode(string $code): ?int
    {
        return $this->id(Book::where('libis_code', $code)->value('id'));
    }

    public function idByMergedLibisCode(string $code): ?int
    {
        return $this->id(DB::table('book_merged_libis_codes')->where('libis_code', $code)->value('book_id'));
    }

    public function keepMergedLibisCode(int $bookId, string $code): void
    {
        DB::table('book_merged_libis_codes')->updateOrInsert([
            'libis_code' => $code,
        ], [
            'book_id' => $bookId,
        ]);
    }

    /**
     * @param array<string, mixed> $columns
     */
    public function create(array $columns): int
    {
        $now = Date::now('UTC');

        return DB::table('books')->insertGetId([
            ...$this->encoded($columns),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param array<string, mixed> $columns
     */
    public function update(int $id, array $columns): void
    {
        DB::table('books')->where('id', $id)->update($this->encoded($columns));
    }

    public function keepLibraryRecord(int $bookId, string $unimarc): void
    {
        DB::table('book_library_records')->updateOrInsert([
            'book_id' => $bookId,
        ], [
            'unimarc' => $unimarc,
            'updated_at' => Date::now('UTC'),
        ]);
    }

    public function delete(int $id): void
    {
        Book::whereKey($id)->delete();
    }

    public function moveListingsAndIsbns(int $fromId, int $toId): void
    {
        ShopBook::where('book_id', $fromId)->update([
            'book_id' => $toId,
        ]);
        BookIsbn::where('book_id', $fromId)->update([
            'book_id' => $toId,
        ]);
    }

    /**
     * An ISBN belongs to one book, so assigning it takes it from another, along with the listings
     * linked through it, in either form: the matcher only links listings that have no book yet.
     */
    public function assignIsbn(int $bookId, string $isbn, string $type): void
    {
        ShopBook::whereIn('book_id', BookIsbn::where('isbn', $isbn)->where('book_id', '!=', $bookId)->select('book_id'))
            ->whereIn(
                DB::raw("replace(replace(isbn, '-', ''), ' ', '')"),
                [Isbn::toIsbn10($isbn) ?? $isbn, Isbn::toIsbn13($isbn) ?? $isbn],
            )
            ->update([
                'book_id' => $bookId,
            ]);
        BookIsbn::upsert(
            [[
                'book_id' => $bookId,
                'isbn' => $isbn,
                'isbn_type' => $type,
            ]],
            ['isbn'],
            ['book_id', 'isbn_type'],
        );
    }

    public function publisherId(string $name): int
    {
        return $this->findOrCreate('publishers', 'name', $name);
    }

    public function seriesId(string $title): int
    {
        return $this->findOrCreate('series', 'title', $title);
    }

    public function authorIdByLibisCode(string $code): ?int
    {
        return $this->id(Author::where('libis_code', $code)->value('id'));
    }

    public function authorIdByName(string $normalizedName): ?int
    {
        return $this->id(Author::where('normalized_name', $normalizedName)->value('id'));
    }

    public function createAuthor(CanonicalAuthor $author): int
    {
        return DB::table('authors')->insertGetId([
            'name' => $author->name,
            'normalized_name' => $author->normalizedName,
            'libis_code' => $author->libisCode,
        ]);
    }

    public function fillAuthorLibisCode(int $authorId, string $code): void
    {
        Author::whereKey($authorId)->whereNull('libis_code')->update([
            'libis_code' => $code,
        ]);
    }

    /**
     * @return list<int> in the order they are credited
     */
    public function authorIds(int $bookId): array
    {
        return [...DB::table('book_authors')
            ->where('book_id', $bookId)
            ->where('role', CanonicalAuthor::AUTHOR)
            ->orderBy('position')
            ->orderBy('author_id')
            ->get(['author_id'])
            ->map(static fn (mixed $row): int => DatabaseRow::from($row)->int('author_id'))];
    }

    /**
     * @return list<string> everyone credited, whatever the role
     */
    public function peopleOf(int $bookId): array
    {
        return array_values(DB::table('book_authors')
            ->join('authors', 'authors.id', '=', 'book_authors.author_id')
            ->where('book_id', $bookId)
            ->get(['name'])
            ->map(static fn (mixed $row): string => DatabaseRow::from($row)->string('name'))
            ->all());
    }

    public function credit(int $bookId, int $authorId, string $role, int $position): void
    {
        DB::table('book_authors')->updateOrInsert([
            'book_id' => $bookId,
            'author_id' => $authorId,
            'role' => $role,
        ], [
            'position' => $position,
        ]);
    }

    public function removeCredits(int $bookId): void
    {
        DB::table('book_authors')->where('book_id', $bookId)->delete();
    }

    private function findOrCreate(string $table, string $column, string $value): int
    {
        return $this->id(DB::table($table)->where($column, $value)->value('id'))
            ?? DB::table($table)->insertGetId([
                $column => $value,
            ]);
    }

    /**
     * @param  array<string, mixed>  $columns
     * @return array<string, mixed>
     */
    private function encoded(array $columns): array
    {
        return array_map(
            static fn (mixed $value): mixed => is_array($value)
                ? PostgresTextArray::encode(array_filter($value, is_string(...)))
                : $value,
            $columns,
        );
    }

    private function id(mixed $value): ?int
    {
        return DatabaseRow::from([
            'id' => $value,
        ])->nullableInt('id');
    }
}
