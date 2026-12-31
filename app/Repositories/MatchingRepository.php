<?php

declare(strict_types=1);

namespace App\Repositories;

use App\DTO\CanonicalAuthor;
use App\Enums\DataSource;
use App\Enums\MatchMethod;
use App\Enums\MatchStatus;
use App\Enums\ShopBookCondition;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookIsbn;
use App\Models\Publisher;
use App\Models\ShopBook;
use App\Support\AuthorNames;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Date;

final class MatchingRepository
{
    private const int ISBN13_LENGTH = 13;

    public function linkByIsbn(string $shopName): int
    {
        return $this->connection()->update(
            "update shop_books sb
                set book_id = bi.book_id,
                    match_status = ?,
                    match_method = ?
               from book_isbns bi, shops s
              where sb.shop_id = s.id
                and s.name = ?
                and sb.isbn is not null
                and replace(replace(sb.isbn, '-', ''), ' ', '') = bi.isbn
                and sb.book_id is null",
            [MatchStatus::Matched->value, MatchMethod::Isbn->value, $shopName],
        );
    }

    /**
     * Links the shop's authors to the canonical ones in the same position of a matched book.
     */
    public function linkAuthors(string $shopName): int
    {
        return $this->connection()->update(
            "update shop_authors sa
                set canonical_author_id = c.author_id
               from (
                     select sba.author_id as shop_author_id,
                            min(ba.author_id) as author_id
                       from shop_book_authors sba
                       join shop_books sb on sb.id = sba.shop_book_id
                       join book_authors ba on ba.book_id = sb.book_id
                                           and ba.position = sba.position
                                           and ba.role = 'author'
                       join shops s on s.id = sb.shop_id
                      where sb.match_status = ?
                        and s.name = ?
                      group by sba.author_id
                    ) c
              where sa.id = c.shop_author_id
                and sa.canonical_author_id is null",
            [MatchStatus::Matched->value, $shopName],
        );
    }

    /**
     * @return list<string>
     */
    public function isbnsWithoutCanonical(): array
    {
        $rows = $this->connection()->select(
            "with candidates as (
                 select replace(replace(sb.isbn, '-', ''), ' ', '') as isbn
                   from shop_books sb
                  where sb.isbn is not null and sb.book_id is null
                  group by 1
             )
             select c.isbn
               from candidates c
              where not exists (select 1 from book_isbns bi where bi.isbn = c.isbn)",
        );
        $isbns = [];
        foreach ($rows as $row) {
            $isbns[] = DatabaseRow::from($row)->string('isbn');
        }

        return $isbns;
    }

    /**
     * @return list<ShopBook> the oldest first, so equally trusted shops always give the same answer
     */
    public function listingsWithIsbn(string $isbn): array
    {
        return [...ShopBook::whereRaw("replace(replace(isbn, '-', ''), ' ', '') = ?", [$isbn])
            ->with('shop')
            ->orderBy('id')
            ->get()];
    }

    public function publisherId(string $name): int
    {
        return Publisher::where('name', $name)->first()->id ?? Publisher::query()->insertGetId([
            'name' => $name,
        ]);
    }

    public function createCanonical(string $isbn, ShopBook $listing, ?int $publisherId): void
    {
        $now = Date::now('UTC');
        $bookId = Book::query()->insertGetId([
            'data_source' => DataSource::ShopInferred->value,
            'title' => ShopBookCondition::bookTitle($listing->title),
            'year' => $listing->year,
            'publisher_id' => $publisherId,
            'type' => $listing->type,
            'format' => $listing->format,
            'upcoming_release' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        BookIsbn::query()->insert([
            'book_id' => $bookId,
            'isbn' => $isbn,
            'isbn_type' => strlen($isbn) === self::ISBN13_LENGTH ? 'isbn13' : 'isbn10',
        ]);
    }

    /**
     * @return array<int, array<int, list<string>>> by book without authors, then by listing
     */
    public function shopAuthorsOfUncreditedBooks(): array
    {
        $rows = $this->connection()->select(
            'select sb.book_id, sb.id, sa.name
               from books b
               join shop_books sb on sb.book_id = b.id
               join shop_book_authors sba on sba.shop_book_id = sb.id
               join shop_authors sa on sa.id = sba.author_id
              where b.data_source = ?
                and not exists (select 1 from book_authors ba where ba.book_id = b.id)
              order by sb.id, sba.position',
            [DataSource::ShopInferred->value],
        );
        $names = [];
        foreach ($rows as $raw) {
            $row = DatabaseRow::from($raw);
            $names[$row->int('book_id')][$row->int('id')][] = $row->string('name');
        }

        return $names;
    }

    /**
     * The library writes "Surname, Name (1883–1956)" and normalises it without the comma, so a shop's
     * "Name Surname" is looked up both ways round. The years count only when one person has the name.
     */
    public function authorId(string $name): int
    {
        $given = AuthorNames::normalize($name);
        $words = explode(' ', $given);
        $surnameFirst = implode(' ', [array_pop($words), ...$words]);

        $exact = Author::whereIn('normalized_name', [$surnameFirst, $given])->orderBy('id')->first();
        if ($exact !== null) {
            return $exact->id;
        }
        $dated = Author::whereRaw(
            'starts_with(normalized_name, ?) or starts_with(normalized_name, ?)',
            ["{$surnameFirst} (", "{$given} ("],
        )->get();

        return $dated->count() === 1
            ? $dated->firstOrFail()->id
            : Author::query()->insertGetId([
                'name' => $name,
                'normalized_name' => $surnameFirst,
            ]);
    }

    /**
     * @param array<int, int> $authorIds by position
     */
    public function creditAuthors(int $bookId, array $authorIds): void
    {
        foreach ($authorIds as $position => $authorId) {
            $this->connection()->table('book_authors')->insert([
                'book_id' => $bookId,
                'author_id' => $authorId,
                'role' => CanonicalAuthor::AUTHOR,
                'position' => $position,
            ]);
        }
    }

    /**
     * The models' own connection, so the raw updates reach the database the models read.
     */
    private function connection(): ConnectionInterface
    {
        return new ShopBook()->getConnection();
    }
}
