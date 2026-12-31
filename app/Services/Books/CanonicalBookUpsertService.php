<?php

declare(strict_types=1);

namespace App\Services\Books;

use App\DTO\CanonicalAuthor;
use App\DTO\CanonicalRecord;
use App\Enums\DataSource;
use App\Models\Book;
use App\Repositories\CanonicalBookRepository;
use App\Support\BookIdentity;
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
        $work = $this->workOf($record);
        $publisherId = $record->publisher === null ? null : $this->books->publisherId($record->publisher);
        $columns = $record->columns;
        $volumeTitle = $work instanceof Book ? $record->volumeTitle($work->title) : null;
        if ($volumeTitle !== null) {
            $columns['title'] = $volumeTitle;
        }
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
            $current = $this->books->get($bookId);
            if (
                $record->isUntitledVolume()
                && $current->data_source === DataSource::Ibiblioteka->value
                && $current->title !== ($record->columns['title'] ?? null)
            ) {
                // The API drops the title of a volume once the library marks it as not significant.
                // The bare citation is no title: it stands in until the work is known.
                $columns['title'] = $current->title;
            }
            if ($current->data_source === DataSource::ShopInferred->value && $record->isFromLibrary() && $record->authors !== []) {
                // The shop's spelling of an author would stay next to the library's.
                $this->books->removeCredits($bookId);
            }
            $this->books->update($bookId, [
                ...$columns,
                ...$this->ownership($current, $record, $publisherId),
            ]);
            if ($record->libisCode !== null && ($current->libis_code ?? $record->libisCode) !== $record->libisCode) {
                $this->books->keepMergedLibisCode($bookId, $record->libisCode);
            }
        }

        if ($record->unimarc !== null) {
            $this->books->keepLibraryRecord($bookId, $record->unimarc);
        }
        foreach ($this->freeIsbns($bookId, $record->isbns) as $isbn => $type) {
            $this->books->assignIsbn($bookId, (string) $isbn, $type);
        }
        $this->creditAuthors($bookId, $record->authors, $work);

        return $bookId;
    }

    private function workOf(CanonicalRecord $record): ?Book
    {
        if ($record->workLibisCode === null) {
            return null;
        }
        $workId = $this->books->idByLibisCode($record->workLibisCode)
            ?? $this->books->idByMergedLibisCode($record->workLibisCode);

        return $workId === null ? null : $this->books->get($workId);
    }

    /**
     * A volume's record names only who joined for that volume, so the authors of the work come first.
     *
     * @param list<CanonicalAuthor> $authors
     */
    private function creditAuthors(int $bookId, array $authors, ?Book $work): void
    {
        $workAuthorIds = $work instanceof Book ? $this->books->authorIds($work->id) : [];
        foreach ($workAuthorIds as $position => $authorId) {
            $this->books->credit($bookId, $authorId, CanonicalAuthor::AUTHOR, $position);
        }
        foreach ($authors as $author) {
            $authorId = $this->authorId($author);
            $isAuthor = $author->role === CanonicalAuthor::AUTHOR;
            if ($isAuthor && in_array($authorId, $workAuthorIds, true)) {
                continue;
            }
            $position = $isAuthor ? count($workAuthorIds) + $author->position : $author->position;
            $this->books->credit($bookId, $authorId, $author->role, $position);
        }
    }

    /**
     * The ISBN decides first; the library's code only when no ISBN is known.
     */
    private function locate(CanonicalRecord $record): ?int
    {
        $byIsbn = $record->isbns === []
            ? null
            : $this->books->idByIsbns(array_keys($record->isbns));
        $byCode = $record->libisCode === null ? null : $this->books->idByLibisCode($record->libisCode);
        if ($byIsbn !== null && $this->isAnotherRecordsBook($this->books->get($byIsbn), $record)) {
            return $byCode;
        }

        if ($byCode === null) {
            return $byIsbn;
        }

        return $byIsbn === null ? $byCode : $this->absorbBookWithoutCode($byIsbn, $byCode);
    }

    /**
     * A volume may list the ISBN of the whole work, and two books may carry one ISBN by mistake.
     */
    private function isAnotherRecordsBook(Book $owner, CanonicalRecord $record): bool
    {
        if ($owner->libis_code === null) {
            return false;
        }
        if ($record->parentLibisCode !== null) {
            return true;
        }
        $title = $record->columns['title'] ?? null;

        return $record->libisCode !== null && $record->libisCode !== $owner->libis_code
            && is_string($title)
            && BookIdentity::areDifferentBooks(
                $owner->title,
                $this->books->peopleOf($owner->id),
                $title,
                array_map(static fn (CanonicalAuthor $author): string => $author->name, $record->authors),
            );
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
        foreach ($this->books->isbnsOfOtherLibraryRecords($bookId, array_keys($isbns)) as $taken) {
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
