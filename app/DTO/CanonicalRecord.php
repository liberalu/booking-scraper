<?php

declare(strict_types=1);

namespace App\DTO;

use App\Enums\DataSource;
use App\Support\Isbn;

/**
 * A book as a library or a shop describes it, ready to be merged into the canonical catalogue.
 */
final readonly class CanonicalRecord
{
    private const array COLUMNS = [
        'title', 'title_full', 'year', 'release_place', 'type', 'format',
        'pages', 'duration', 'dimensions', 'language', 'translated_from',
        'description', 'cover_url', 'upcoming_release', 'udc_codes',
        'subjects', 'audience', 'libis_rating', 'libis_review_count',
        'source_url', 'languages', 'edition', 'work_code', 'work_title',
        'original_title', 'binding',
    ];
    private const array LIST_COLUMNS = ['languages', 'translated_from', 'udc_codes', 'subjects'];
    private const string CITATION_BREAK = '. ';
    private const string UNKNOWN_ISBN_TYPE = 'unknown';
    private const string ISBN10 = 'isbn10';
    private const string ISBN13 = 'isbn13';

    /**
     * @param ?string $dataSource null when the record does not say
     * @param ?string $parentLibisCode the multi-volume work this record is a volume of
     * @param ?string $workLibisCode the same, also when only the catalogue record names it
     * @param ?string $volumeCitation "Author. Title of the work, T. 5", when the volume has no title of its own
     * @param array<string, mixed> $columns columns of `books` the record gives a value for
     * @param array<array-key, string> $isbns type by ISBN, each with its other form
     * @param list<CanonicalAuthor> $authors
     */
    private function __construct(
        public ?string $dataSource,
        public ?string $libisCode,
        public ?string $parentLibisCode,
        public ?string $workLibisCode,
        private ?string $volumeCitation,
        public ?string $publisher,
        public ?string $series,
        public ?string $unimarc,
        public array $columns,
        public array $isbns,
        public array $authors,
    ) {
    }

    /**
     * @param array<string, mixed> $item
     */
    public static function from(array $item): self
    {
        $dataSource = $item['data_source'] ?? null;
        $authors = $item['authors'] ?? null;

        return new self(
            dataSource: is_string($dataSource) ? $dataSource : null,
            libisCode: self::text($item['libis_code'] ?? null),
            parentLibisCode: self::text($item['parent_libis_code'] ?? null),
            workLibisCode: self::text($item['parent_libis_code'] ?? $item['parent_record_code'] ?? null),
            volumeCitation: self::text($item['volume_citation'] ?? null),
            publisher: self::text($item['publisher'] ?? null),
            series: self::text($item['series'] ?? null),
            unimarc: self::text($item['unimarc'] ?? null),
            columns: self::columns($item),
            isbns: self::isbns($item['isbns'] ?? null),
            authors: array_values(array_filter(array_map(
                static fn (mixed $entry): ?CanonicalAuthor => is_array($entry) ? CanonicalAuthor::from($entry) : null,
                is_array($authors) ? $authors : [],
            ))),
        );
    }

    public function isFromLibrary(): bool
    {
        return $this->dataSource === DataSource::Ibiblioteka->value;
    }

    public function isUntitledVolume(): bool
    {
        return $this->volumeCitation !== null;
    }

    /**
     * The volume's title within its work, without the author the citation starts with.
     */
    public function volumeTitle(string $workTitle): ?string
    {
        $citation = self::CITATION_BREAK . $this->volumeCitation;
        $at = strrpos($citation, self::CITATION_BREAK . $workTitle . ',');

        return $at === false ? null : substr($citation, $at + strlen(self::CITATION_BREAK));
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private static function columns(array $item): array
    {
        $columns = [];
        foreach (self::COLUMNS as $column) {
            $value = $item[$column] ?? null;
            if ($value === null) {
                continue;
            }
            $columns[$column] = in_array($column, self::LIST_COLUMNS, true) ? self::texts($value) : $value;
        }

        return $columns;
    }

    /**
     * @return array<array-key, string>
     */
    private static function isbns(mixed $entries): array
    {
        $isbns = [];
        foreach (is_array($entries) ? $entries : [] as $entry) {
            $raw = is_array($entry) ? ($entry['isbn'] ?? null) : $entry;
            $isbn = is_string($raw) ? Isbn::normalize($raw) : '';
            if ($isbn === '' || isset($isbns[$isbn])) {
                continue;
            }
            $type = is_array($entry) ? $entry['type'] ?? null : null;
            $isbns[$isbn] = is_string($type) && $type !== '' ? $type : self::UNKNOWN_ISBN_TYPE;

            $isIsbn13 = strlen($isbn) === 13;
            $otherForm = $isIsbn13 ? Isbn::toIsbn10($isbn) : Isbn::toIsbn13($isbn);
            if ($otherForm !== null) {
                $isbns[$otherForm] ??= $isIsbn13 ? self::ISBN10 : self::ISBN13;
            }
        }

        return $isbns;
    }

    /**
     * @return list<string>|null
     */
    private static function texts(mixed $values): ?array
    {
        return is_array($values)
            ? array_values(array_filter(array_map(self::text(...), $values), is_string(...)))
            : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
