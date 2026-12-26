<?php

declare(strict_types=1);

namespace App\Services\Books;

use App\DTO\CanonicalAuthor;
use App\DTO\CanonicalRecord;
use App\Enums\DataSource;
use App\Models\Book;
use App\Repositories\CanonicalBookRepository;
use App\Support\Isbn;

/**
 * Merges one library or shop record into the canonical catalogue.
 */
final readonly class CanonicalBookUpsertService
{
    public function __construct(
        private CanonicalBookRepository $books = new CanonicalBookRepository(),
    ) {
    }

    /**
     * @param  array<string, mixed>  $item  as a parser or the synthesis step describes the book
     * @return int the id of the book
     */
    public function upsert(array $item): int
    {
        $record = CanonicalRecord::from($item);

        return $this->books->transaction(fn (): int => $this->save($record));
    }

    private function save(CanonicalRecord $record): int
    {
        $bookId = $this->locate($record);
        $publisherId = $record->publisher === null ? null : $this->books->publisherId($record->publisher);
        $columns = $record->columns;
        if ($record->series !== null) {
            $columns['series_id'] = $this->books->seriesId($record->series);
        }

        if ($bookId === null) {
            $bookId = $this->books->create($columns + [
                'data_source' => $record->dataSource ?? DataSource::Ibiblioteka->value,
                'libis_code' => $record->libisCode,
                'publisher_id' => $publisherId,
                'upcoming_release' => false,
            ]);
        } else {
            $this->books->update($bookId, [
                ...$columns,
                ...$this->ownership($this->books->get($bookId), $record, $publisherId),
            ]);
        }

        foreach ($this->freeIsbns($bookId, $record->isbns) as $isbn => $type) {
            $this->books->assignIsbn($bookId, (string) $isbn, $type);
        }
        foreach ($record->authors as $author) {
            $this->books->credit($bookId, $this->authorId($author), $author->role, $author->position);
        }

        return $bookId;
    }

    /**
     * The ISBN decides first; the library's code only when no ISBN is known.
     */
    private function locate(CanonicalRecord $record): ?int
    {
        $byIsbn = $record->isbns === []
            ? null
            : $this->books->idByIsbns(array_map(strval(...), array_keys($record->isbns)));
        $byCode = $record->libisCode === null ? null : $this->books->idByLibisCode($record->libisCode);

        return $byIsbn !== null && $byCode !== null && $byIsbn !== $byCode
            ? $this->absorbBookWithoutCode($byIsbn, $byCode)
            : $byIsbn ?? $byCode;
    }

    /**
     * The library's record exists, but a canonical synthesised from shop data
     * owns the ISBN. libis_code is unique, so the two become the library's one.
     * An owner with a code of its own is another library record and stays apart.
     */
    private function absorbBookWithoutCode(int $ownerId, int $libraryId): int
    {
        $owner = $this->books->get($ownerId);
        if ($owner->libis_code !== null) {
            return $libraryId;
        }

        $this->books->moveListingsAndIsbns($ownerId, $libraryId);
        if ($owner->data_source === DataSource::ShopInferred->value) {
            $this->books->delete($ownerId);
        }

        return $libraryId;
    }

    /**
     * Library records sometimes list the ISBN of a related book as well, so
     * one never takes an ISBN, in either form, from another.
     *
     * @param  array<array-key, string> $isbns type by ISBN
     * @return array<array-key, string>
     */
    private function freeIsbns(int $bookId, array $isbns): array
    {
        foreach ($this->books->isbnsOfOtherLibraryRecords($bookId, array_map(strval(...), array_keys($isbns))) as $taken) {
            unset($isbns[$taken], $isbns[Isbn::toIsbn10($taken) ?? ''], $isbns[Isbn::toIsbn13($taken) ?? '']);
        }

        return $isbns;
    }

    /**
     * What an existing book takes from the record beyond its description. Only
     * the library may take over a book, and a known publisher or code stays.
     *
     * @return array<string, int|string|null>
     */
    private function ownership(Book $current, CanonicalRecord $record, ?int $publisherId): array
    {
        $columns = [];
        if ($current->data_source === DataSource::ShopInferred->value && $record->isFromLibrary()) {
            $columns['data_source'] = DataSource::Ibiblioteka->value;
            $columns['libis_code'] = $record->libisCode;
        }
        if ($current->publisher_id === null && $publisherId !== null) {
            $columns['publisher_id'] = $publisherId;
        }
        if ($current->libis_code === null && $record->libisCode !== null) {
            $columns['libis_code'] = $record->libisCode;
        }

        return $columns;
    }

    private function authorId(CanonicalAuthor $author): int
    {
        $byCode = $author->libisCode === null ? null : $this->books->authorIdByLibisCode($author->libisCode);
        $authorId = $byCode ?? $this->books->authorIdByName($author->normalizedName);
        if ($authorId === null) {
            return $this->books->createAuthor($author);
        }
        if ($author->libisCode !== null) {
            $this->books->fillAuthorLibisCode($authorId, $author->libisCode);
        }

        return $authorId;
    }
}
