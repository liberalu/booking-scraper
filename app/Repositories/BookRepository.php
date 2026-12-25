<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Books\DataSource;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;

final readonly class BookRepository
{
    public function __construct(
        private DatabaseManager $database,
    ) {
    }

    public function ownerIdForIsbn(string $isbn): ?int
    {
        $id = $this->connection()->table('book_isbns')->where('isbn', $isbn)->value('book_id');

        return DatabaseRow::from([
            'id' => $id,
        ])->nullableInt('id');
    }

    public function createManual(
        string $title,
        ?string $isbn,
        string $author,
        string $publisher,
        ?int $year,
    ): int {
        return $this->connection()->transaction(function () use ($title, $isbn, $author, $publisher, $year): int {
            $publisherId = $this->publisherId($publisher);
            $bookId = $this->connection()->table('books')->insertGetId([
                'data_source' => DataSource::Manual->value,
                'title' => $title,
                'year' => $year,
                'publisher_id' => $publisherId,
            ], 'id');

            if ($isbn !== null) {
                $this->attachIsbn($bookId, $isbn);
            }

            $this->attachAuthor($bookId, $author);

            return $bookId;
        });
    }

    /**
     * @return list<string>
     */
    public function isbns(int $bookId): array
    {
        return array_values(array_filter(
            $this->connection()->table('book_isbns')->where('book_id', $bookId)->pluck('isbn')->all(),
            is_string(...),
        ));
    }

    /**
     * @param  list<string>  $isbns
     * @param  list<string>  $authors  names credited with the author role; other roles are untouched
     */
    public function update(
        int $bookId,
        string $title,
        array $isbns,
        array $authors,
        string $publisher,
        ?int $year,
    ): void {
        $this->connection()->transaction(function () use ($bookId, $title, $isbns, $authors, $publisher, $year): void {
            $this->connection()->table('books')->where('id', $bookId)->update([
                'title' => $title,
                'year' => $year,
                'publisher_id' => $this->publisherId($publisher),
                'updated_at' => Date::now('UTC'),
            ]);

            $current = $this->isbns($bookId);
            $this->connection()->table('book_isbns')
                ->where('book_id', $bookId)
                ->whereNotIn('isbn', $isbns)
                ->delete();
            foreach (array_diff($isbns, $current) as $isbn) {
                $this->attachIsbn($bookId, $isbn);
            }

            $credited = $this->connection()->table('book_authors')
                ->join('authors', 'authors.id', '=', 'book_authors.author_id')
                ->where([
                    'book_id' => $bookId,
                    'role' => 'author',
                ])
                ->orderBy('position')
                ->pluck('name')
                ->all();
            if ($credited !== $authors) {
                $this->connection()->table('book_authors')
                    ->where([
                        'book_id' => $bookId,
                        'role' => 'author',
                    ])
                    ->delete();
                foreach ($authors as $position => $author) {
                    $this->attachAuthor($bookId, $author, $position);
                }
            }
        });
    }

    private function attachIsbn(int $bookId, string $isbn): void
    {
        $this->connection()->table('book_isbns')->insert([
            'book_id' => $bookId,
            'isbn' => $isbn,
            'isbn_type' => strlen($isbn) === 13 ? 'isbn13' : 'isbn10',
        ]);
    }

    private function publisherId(string $publisher): ?int
    {
        $name = trim($publisher);
        if ($name === '') {
            return null;
        }

        $id = $this->connection()->table('publishers')->where('name', $name)->value('id');

        return $id !== null
            ? DatabaseRow::from([
                'id' => $id,
            ])->int('id')
            : $this->connection()->table('publishers')->insertGetId([
                'name' => $name,
            ], 'id');
    }

    private function attachAuthor(int $bookId, string $author, int $position = 0): void
    {
        $name = trim($author);
        if ($name === '') {
            return;
        }

        $normalised = preg_replace('/\s+/', ' ', mb_strtolower($name)) ?? $name;
        $authorId = $this->connection()->table('authors')
            // The library import drops the comma of "Surname, Name" when it normalises.
            ->whereIn('normalized_name', [$normalised, str_replace(',', '', $normalised)])
            ->value('id');
        $authorId = $authorId !== null
            ? DatabaseRow::from([
                'id' => $authorId,
            ])->int('id')
            : $this->connection()->table('authors')->insertGetId([
                'name' => $name,
                'normalized_name' => $normalised,
            ], 'id');

        $this->connection()->table('book_authors')->insertOrIgnore([
            'book_id' => $bookId,
            'author_id' => $authorId,
            'role' => 'author',
            'position' => $position,
        ]);
    }

    private function connection(): ConnectionInterface
    {
        return $this->database->connection();
    }
}
