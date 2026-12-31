<?php

declare(strict_types=1);

namespace App\Parsers\Ibiblioteka;

use App\DTO\ParsedListing;
use App\DTO\ParsedProduct;
use App\Parsers\DiscoveryParser;
use App\Parsers\IbibliotekaSearchParser;
use App\Parsers\ProductParser;
use App\Parsers\ScanUrlRewriter;
use App\Parsers\Value;

final class Parser implements DiscoveryParser, IbibliotekaSearchParser, ProductParser, ScanUrlRewriter
{
    private const string COVER_BASE = 'https://ibiblioteka.lt';
    private const string DETAIL_PATH = '/metis-api/bibliographic-records/public/';
    private const array ROLE_CODES = [
        '070' => 'author',
        '080' => 'author',
        '730' => 'translator',
        '550' => 'narrator',
        '440' => 'illustrator',
        '340' => 'editor',
        '220' => 'compiler',
    ];
    private const string PAGES = '/\d+(?=\s*(?:p\b|psl\.))/u';

    /**
     * "173, [2] p.": the numbered pages, then the unnumbered ones. Some records spell p. or с. in Cyrillic.
     */
    private const string PAGES_WITH_UNNUMBERED = '/\d+(?=\]?(?:\s*,\s*\[?\d+\])*\s*[pрс]\b)/u';

    private const string DURATION = '/\d+\s*(?:val|min|sek)\.?(?:[^)]*)/u';
    private const string YEAR = '/\b(?:1[89]\d{2}|20\d{2})\b/';
    private const string DIMENSIONS = '/(\d+)\s*cm/u';
    private const array AUDIO_KEYWORDS = ['mp3', 'audio', 'val.,', 'min.,'];

    public static function parseSearchResponse(string $json): ParsedListing
    {
        $data = Value::map(json_decode($json, true));
        $results = Value::map($data['results'] ?? null);
        $items = Value::listOfMaps($results['content'] ?? null);

        $products = [];
        foreach ($items as $item) {
            $id = Value::scalarString($item['id'] ?? null);
            if (in_array($id, [null, '', '0'], true)) {
                continue;
            }

            [$year, $publisher] = self::parsePublicationView($item['publicationView'] ?? '');
            $bookType = self::inferType($item['publicationFormat'] ?? null, '');

            $products[] = [
                'url' => self::COVER_BASE . self::DETAIL_PATH . $id,
                'title' => Value::nonEmptyString($item['titleView'] ?? null)
                    ?? Value::nonEmptyString($item['titleFull'] ?? null),
                'sku' => Value::nonEmptyString($item['code'] ?? null),
                'year' => $year,
                'publisher' => $publisher,
                'type' => $bookType,
                'format' => $bookType === 'book' ? null : $bookType,

                'is_book_product' => true,
                'book_score' => 5,
            ];
        }

        return ParsedListing::of($products);
    }

    public static function parseCategoryPage(string $json): ParsedListing
    {
        return self::parseSearchResponse($json);
    }

    /**
     * @return list<string>
     */
    public static function parseSitemapUrls(string $xml, ?callable $fetchChild = null): array
    {
        return [];
    }

    /**
     * @return array{url: string, headers: array<string, string>}
     */
    public static function rewriteScanUrl(string $url): array
    {
        return [
            'url' => $url,
            'headers' => [
                'Accept' => 'application/json',
            ],
        ];
    }

    public static function parseProductPage(string $json): ParsedProduct
    {
        $raw = json_decode($json, true);
        if (!is_array($raw)) {
            return self::emptyResult();
        }

        $raw = Value::map($raw);
        $physical = Value::scalarString($raw['allPhysicalAttributes'] ?? null) ?? '';
        $pubFormat = Value::nonEmptyString($raw['publicationFormat'] ?? null);
        $bookType = self::inferType($pubFormat, $physical);

        $pages = null;
        $duration = null;
        if ($physical !== '') {
            if ($bookType === 'audio') {
                $duration = preg_match(self::DURATION, $physical, $m) === 1
                    ? rtrim(trim($m[0]), ',;')
                    : null;
            } else {
                // What follows "+" or "(" describes an insert, not the book.
                $book = substr($physical, 0, strcspn($physical, '+('));
                $pages = preg_match(self::PAGES, $physical, $m) === 1
                    || preg_match(self::PAGES_WITH_UNNUMBERED, $book, $m) === 1 ? (int) $m[0] : null;
            }
        }

        $cover = Value::nonEmptyString($raw['coverUrl'] ?? null);
        if ($cover !== null && str_starts_with($cover, '/')) {
            $cover = self::COVER_BASE . $cover;
        }

        $year = null;
        if (is_string($raw['publicationDate'] ?? null)
            && preg_match(self::YEAR, $raw['publicationDate'], $m) === 1) {
            $year = (int) $m[0];
        }

        $isbns = [];
        foreach (is_array($raw['isbn'] ?? null) ? $raw['isbn'] : [] as $rawIsbn) {
            if (!is_string($rawIsbn) || $rawIsbn === '') {
                continue;
            }
            $cleaned = str_replace(['-', ' '], '', $rawIsbn);
            $isbns[] = [
                'isbn' => $rawIsbn,
                'type' => match (strlen($cleaned)) {
                    13 => 'isbn13',
                    10 => 'isbn10',
                    default => 'unknown',
                },
            ];
        }

        $unimarc = Unimarc::from($raw['unimarcContentHtml'] ?? null);
        $languages = self::languageNames($raw['languages'] ?? null, $unimarc->unnamedLanguages());
        $translatedFrom = self::languageNames(
            $raw['translatedFromLanguages'] ?? null,
            $unimarc->unnamedOriginalLanguages(),
        );
        // An untitled volume is only cited: "Author. Title of the work, T. 5".
        $title = Value::nonEmptyString($raw['title'] ?? null);
        $citation = Value::nonEmptyString($raw['source'] ?? null);
        [$workCode, $workTitle] = self::work($raw['workAuthority'] ?? null);

        $audienceRaw = is_array($raw['audience'] ?? null) ? $raw['audience'] : [];
        $audience = isset($audienceRaw[0]) && is_array($audienceRaw[0])
            ? Value::nonEmptyString($audienceRaw[0]['nameLt'] ?? null)
            : null;

        $rateAverage = Value::float($raw['rateAverage'] ?? null);
        $rateNumber = Value::integer($raw['rateNumber'] ?? null);
        $rateAverage = $rateAverage === 0.0 ? null : $rateAverage;
        $rateNumber = $rateNumber === 0 ? null : $rateNumber;

        return new ParsedProduct([
            '_emit_as' => 'book',
            ParsedProduct::VOLUME_URLS => self::partUrls($raw),
            'is_book_product' => true,
            'book_score' => 5,
            'book_score_reasons' => [[
                'reason' => 'ibiblioteka_national_library',
            ]],
            'data_source' => 'ibiblioteka',
            'libis_code' => Value::nonEmptyString($raw['code'] ?? null),
            'parent_libis_code' => Value::nonEmptyString($raw['sourceId'] ?? null),
            'parent_record_code' => $unimarc->parentCode(),
            'title' => $title ?? $citation,
            'volume_citation' => $title === null ? $citation : null,
            'title_full' => Value::nonEmptyString($raw['titleFull'] ?? null),
            'year' => $year,
            'publisher' => Value::nonEmptyString($raw['publisher'] ?? null) ?? $unimarc->producer(),
            'series' => Value::nonEmptyString($raw['seriesView'] ?? null),
            'release_place' => Value::nonEmptyString($raw['releasePlace'] ?? null),
            'type' => $bookType,
            'format' => $pubFormat,
            'pages' => $pages,
            'duration' => $duration,
            'dimensions' => self::parseDimensions($physical),
            'language' => $languages[0] ?? null,
            'languages' => $languages === [] ? null : $languages,
            'translated_from' => $translatedFrom === [] ? null : $translatedFrom,
            'description' => self::summary($raw['summary'] ?? null),
            'cover_url' => $cover,
            'upcoming_release' => self::boolean($raw['upcomingRelease'] ?? null),
            'udc_codes' => self::nonEmptyValue($raw['udcSubjectsCodes'] ?? null),
            'subjects' => self::nonEmptyValue($raw['rubricSubjectView'] ?? null),
            'audience' => $audience,
            'libis_rating' => $rateAverage,
            'libis_review_count' => $rateNumber,
            'edition' => Value::nonEmptyString($raw['editionInfoView'] ?? null),
            'work_code' => $workCode,
            'work_title' => $workTitle,
            'original_title' => $unimarc->originalTitle(),
            'binding' => $unimarc->binding(),
            'unimarc' => $unimarc->text,
            'isbns' => $isbns,
            'authors' => self::extractAuthors($raw),
        ]);
    }

    /**
     * The API sends a list of paragraphs; it used to send one string.
     */
    private static function summary(mixed $summary): ?string
    {
        $paragraphs = array_filter(
            array_map(Value::nonEmptyString(...), is_array($summary) ? $summary : [$summary]),
            is_string(...),
        );

        return $paragraphs === [] ? null : implode("\n\n", $paragraphs);
    }

    /**
     * The API stopped sending `code` and gives only the names.
     *
     * @param list<string> $unnamed
     *
     * @return list<string>
     */
    private static function languageNames(mixed $languages, array $unnamed): array
    {
        $names = [];
        foreach (is_array($languages) ? $languages : [] as $language) {
            $name = is_array($language)
                ? Value::nonEmptyString($language['code'] ?? null) ?? Value::nonEmptyString($language['nameLt'] ?? null)
                : null;
            if ($name !== null) {
                $names[] = $name;
            }
        }

        return array_values(array_unique([...$names, ...$unnamed]));
    }

    /**
     * A collection lists every work in it and is an edition of none of them.
     *
     * @return array{?string, ?string}
     */
    private static function work(mixed $works): array
    {
        $found = [];
        foreach (is_array($works) ? $works : [] as $work) {
            $code = is_array($work) ? Value::nonEmptyString($work['code'] ?? null) : null;
            if ($code !== null) {
                $found[$code] = [$code, Value::nonEmptyString($work['titleLt'] ?? null)];
            }
        }

        return count($found) === 1 ? reset($found) : [null, null];
    }

    /**
     * By id, as the search does, so that a volume it also lists stays one URL.
     *
     * @param  array<string, mixed>  $raw
     * @return list<string>
     */
    private static function partUrls(array $raw): array
    {
        $parts = is_array($raw['parts'] ?? null) ? $raw['parts'] : [];
        if (!self::boolean($raw['multipart'] ?? null) || $parts === []) {
            return [];
        }

        $urls = [];
        foreach ($parts as $part) {
            $id = is_array($part) ? Value::scalarString($part['id'] ?? $part['code'] ?? null) : null;
            if ($id !== null && $id !== '') {
                $urls[] = self::COVER_BASE . self::DETAIL_PATH . $id;
            }
        }

        return $urls;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return list<array{name: string, libis_code: string|null, role: string, position: int}>
     */
    private static function extractAuthors(array $raw): array
    {
        $out = [];
        $rolePosition = [];

        foreach (is_array($raw['authorViews'] ?? null) ? $raw['authorViews'] : [] as $view) {
            if (!is_array($view)) {
                continue;
            }

            $name = Value::nonEmptyString($view['titleLt'] ?? null)
                ?? Value::nonEmptyString($view['value'] ?? null);
            if ($name === null) {
                continue;
            }
            $code = Value::nonEmptyString($view['code'] ?? null);
            $key = 'author|' . ($code ?? $name);
            if (isset($out[$key])) {
                continue;
            }
            $position = $rolePosition['author'] ?? 0;
            $out[$key] = [
                'name' => $name,
                'libis_code' => $code,
                'role' => 'author',
                'position' => $position,
            ];
            $rolePosition['author'] = $position + 1;
        }

        foreach (is_array($raw['persons'] ?? null) ? $raw['persons'] : [] as $person) {
            if (!is_array($person)) {
                continue;
            }
            $name = Value::nonEmptyString($person['titleLt'] ?? null)
                ?? Value::nonEmptyString($person['name'] ?? null);
            if ($name === null) {
                continue;
            }
            $code = Value::nonEmptyString($person['code'] ?? null);

            foreach (is_array($person['types'] ?? null) ? $person['types'] : [] as $type) {
                $roleCode = is_array($type) ? Value::nonEmptyString($type['code'] ?? null) : null;
                $role = $roleCode === null ? null : (self::ROLE_CODES[$roleCode] ?? null);
                if ($role === null) {
                    continue;
                }
                $key = $role . '|' . ($code ?? $name);
                if (isset($out[$key])) {
                    continue;
                }
                $position = $rolePosition[$role] ?? 0;
                $out[$key] = [
                    'name' => $name,
                    'libis_code' => $code,
                    'role' => $role,
                    'position' => $position,
                ];
                $rolePosition[$role] = $position + 1;
            }
        }

        return array_values($out);
    }

    /**
     * @return array{int|null, string|null}
     */
    private static function parsePublicationView(mixed $view): array
    {
        if (!is_string($view)) {
            return [null, null];
        }

        $year = preg_match(self::YEAR, $view, $m) === 1 ? (int) $m[0] : null;

        $publisher = null;
        if (str_contains($view, ':')) {
            $afterColon = trim(explode(':', $view, 2)[1]);

            $clean = rtrim(preg_replace(self::YEAR, '', $afterColon) ?? $afterColon, ' ,.()');
            $publisher = trim($clean);
            if ($publisher === '') {
                $publisher = null;
            }
        }

        return [$year, $publisher];
    }

    private static function inferType(mixed $pubFormat, string $physical): string
    {
        if ($pubFormat === 'SOUND') {
            return 'audio';
        }
        if ($pubFormat === 'ELECTRONIC') {
            $lower = strtolower($physical);
            foreach (self::AUDIO_KEYWORDS as $keyword) {
                if (str_contains($lower, $keyword)) {
                    return 'audio';
                }
            }

            return 'ebook';
        }

        return 'book';
    }

    private static function parseDimensions(string $physical): ?string
    {
        return preg_match(self::DIMENSIONS, $physical, $m) === 1 ? "{$m[1]} cm" : null;
    }

    private static function emptyResult(): ParsedProduct
    {
        return new ParsedProduct([
            'title' => null,
            'author' => null,
            'isbn' => null,
            'sku' => null,
            'publisher' => null,
            'year' => null,
            'format' => null,
            'price' => null,
            'price_original' => null,
            'in_stock' => null,
            'image_url' => null,
            'categories' => [],
            'description' => null,
            'pages' => null,
            'cover_type' => null,
            'duration' => null,
            'narrator' => null,
            'translator' => null,
            'schema_types' => [],
            'is_book_product' => false,
            'book_score' => 0,
            'book_score_reasons' => [],
            'type' => 'book',
            'planned_availability_date' => null,
            'rating' => null,
            'review_count' => null,
        ]);
    }

    private static function boolean(mixed $value): bool
    {
        return in_array($value, [true, 1, '1'], true);
    }

    private static function nonEmptyValue(mixed $value): mixed
    {
        return in_array($value, [null, '', []], true) ? null : $value;
    }
}
