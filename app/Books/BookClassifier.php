<?php

declare(strict_types=1);

namespace App\Books;

use App\Support\Isbn;

final class BookClassifier
{
    private const array BOOK_CATEGORY_LABELS = [
        'negrožinė literatūra',
        'grožinė literatūra',
        'knygos vaikams ir jaunimui',
        'knygos anglų kalba',
        'audioknygos',
    ];
    private const array NON_BOOK_CATEGORY_KEYWORDS = [
        'žaisl',
        'album',
        'viskas namams',
        'jaukiems namams',
        'šventinė atributika',
    ];

    /**
     * Shelves that mix goods with real books: only a book ISBN tells them apart.
     */
    private const array NON_BOOK_WITHOUT_ISBN_CATEGORY_KEYWORDS = [self::STATIONERY_CATEGORY];

    private const string STATIONERY_CATEGORY = 'darbo knygos ir kalendoriai';
    private const string TAROT_CATEGORY = 'taro ir orakulo kortos';

    /**
     * Shelves of goods. Shops put a few books on them, so an ISBN outweighs the shelf unless the title names the goods too.
     */
    private const array GOODS_SHELVES = [
        'kanceliarinės prekės mokyklai',
        'sieniniai kalendoriai',
        'darbo kalendoriai',
        'stalo kalendoriai',
        'stalo žaidimai',
        'pop, rock ir kiti muzikos cd',
        'folkloras cd',
        'originalūs lietuvių kompozitorių kūriniai cd',
        'dainuojamoji poezija cd',
        'muzika vaikams cd',
        'koncertai dvd',
        'filmai vaikams dvd',
        'dokumentiniai filmai (dvd)',
        'vaidybiniai filmai (dvd)',
        'vaidybiniai ir dokumentiniai filmai (dvd)',
        'rusų kino klasika (dvd)',
    ];

    private const string GOODS_TITLE = '/žaidimas|kortelės|kortos|\bloto\b|domino|tarot|oracle|kalendorius|\((?:\d+\s*)?cd\)/u';
    private const array SPOKEN_CD_SHELVES = [
        'audioknygos',
        'audio pasakos vaikams (cd)',
        'informaciniai ir mokomieji cd',
        'dalykinė literatūra',
        'vadovėliai ir pratybos',
    ];

    /**
     * "(DVD)" is the product itself; "(su DVD)" is a book with a disc.
     */
    private const string DVD_TITLE = '/\((?:\d+\s*)?dvd\)/u';

    private const string CD_TITLE = '/\((?:\d+\s*)?cd\)/u';
    private const string SPOKEN_CD_TITLE = '/audio\s?knyg|pasak|apsakym|skaito/u';
    private const string NOTEBOOK_TITLE = '/^\s*užraš(?:inė|ų knygel)/u';
    private const array AUDIO_FORMATS = ['audiobook', 'audio', 'audiobookas'];
    private const array EBOOK_FORMATS = ['ebook', 'e-book', 'eknyga', 'e-knyga', 'elektroninė knyga'];
    private const array BOOK_FORMATS = ['book', 'hardcover', 'paperback'];
    private const array GAME_OR_TOY_PATTERNS = [
        '/^\s*stalo\s+žaidim/u',
        '/^\s*kort[ųu]\s+žaidim/u',
        '/^\s*edukacinis\s+žaidim/u',
        '/^\s*dėlion/u',
        '/\bpuzzle\b/u',
        '/\blego\b/u',
        '/^\s*žaislas\b/u',
    ];

    /**
     * @param  array<string, mixed>  $data
     * @return array{score: int, is_book_product: bool, reasons: list<array{key: string, points: int}>, has_primary_book_signal: bool}
     */
    public static function classify(array $data): array
    {
        $title = $data['title'] ?? null;
        if (!is_string($title) || trim($title) === '') {
            return [
                'score' => 0,
                'is_book_product' => false,
                'reasons' => [[
                    'key' => 'no_title',
                    'points' => 0,
                ]],
                'has_primary_book_signal' => false,
            ];
        }

        $categories = $data['categories'] ?? null;
        $hasBookCategory = self::categoriesContainLabels($categories, self::BOOK_CATEGORY_LABELS);
        $isbn = $data['isbn'] ?? null;
        $validIsbn = Isbn::isValid(is_string($isbn) ? $isbn : null);
        $isGoodsWithIsbn = self::isGoods($data);
        $hasNonBookCategory = $isGoodsWithIsbn || self::categoriesContainKeywords(
            $categories,
            $validIsbn
                ? self::NON_BOOK_CATEGORY_KEYWORDS
                : [...self::NON_BOOK_CATEGORY_KEYWORDS, ...self::NON_BOOK_WITHOUT_ISBN_CATEGORY_KEYWORDS],
        );
        $author = $data['author'] ?? null;
        $hasAuthor = is_string($author) && trim($author) !== '';

        $hasBookMetadata = array_any(
            ['pages', 'cover_type', 'year', 'translator', 'narrator', 'duration', 'format'],
            static fn (string $field): bool => ($data[$field] ?? '') !== '',
        );

        $titleIsNonBook = self::titleLooksLikeGameOrToy($title);
        $signals = [
            ['book_categories', $hasBookCategory, 3],
            ['valid_isbn', $validIsbn, 3],
            ['author_present', $hasAuthor, 2],
            ['book_metadata', $hasBookMetadata, 2],
            ['game_toy_title', $titleIsNonBook, -3],
            ['non_book_categories', $hasNonBookCategory, -4],
        ];

        $score = 0;
        $reasons = [];
        foreach ($signals as [$key, $fired, $points]) {
            $awarded = $fired ? $points : 0;
            $score += $awarded;
            $reasons[] = [
                'key' => $key,
                'points' => $awarded,
            ];
        }

        $blockedBy = match (true) {
            $isGoodsWithIsbn => 'blocked_goods_with_isbn',
            $hasNonBookCategory && !($hasBookCategory || $validIsbn || $hasAuthor) => 'blocked_non_book_category',
            $titleIsNonBook && !($hasBookCategory || $validIsbn || $hasBookMetadata) => 'blocked_game_toy_title',
            default => null,
        };
        if ($blockedBy !== null) {
            $reasons[] = [
                'key' => $blockedBy,
                'points' => 0,
            ];
        }

        $hasPrimary = $hasBookCategory || $validIsbn || ($hasAuthor && $hasBookMetadata);

        return [
            'score' => $score,
            'is_book_product' => $score >= 3 && $hasPrimary && !$isGoodsWithIsbn,
            'reasons' => $reasons,
            'has_primary_book_signal' => $hasPrimary,
        ];
    }

    /**
     * A listing card carries too little metadata for the full score, so a card
     * is turned away only on positive evidence that it is not a book.
     *
     * @param  array<string, mixed>  $card
     */
    public static function rejectsListing(array $card): bool
    {
        if (($card['type'] ?? null) === 'non_book') {
            return true;
        }

        foreach (self::classify($card)['reasons'] as $reason) {
            if (str_starts_with($reason['key'], 'blocked_')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function inferType(array $data): string
    {
        if (self::isGoods($data)) {
            return 'non_book';
        }

        $format = $data['format'] ?? null;
        $normalized = is_string($format) ? self::normalizeText($format) : '';

        if (in_array($normalized, self::AUDIO_FORMATS, true)) {
            return 'audio';
        }
        if (in_array($normalized, self::EBOOK_FORMATS, true)) {
            return 'ebook';
        }
        if (in_array($normalized, self::BOOK_FORMATS, true)) {
            return 'book';
        }

        $categories = $data['categories'] ?? null;
        if (self::categoriesContainKeywords($categories, ['audiokny'])) {
            return 'audio';
        }
        if (self::categoriesContainKeywords($categories, ['e-knyg', 'eknyg', 'elektronin'])) {
            return 'ebook';
        }

        return self::classify($data)['is_book_product'] ? 'book' : 'non_book';
    }

    /**
     * Films, music, calendars, notebooks and games. Audiobooks on CD are not goods.
     *
     * @param array<string, mixed> $data
     */
    public static function isGoods(array $data): bool
    {
        $title = $data['title'] ?? null;
        if (!is_string($title)) {
            return false;
        }
        $categories = $data['categories'] ?? null;
        $normalized = self::normalizeText($title);

        $isbn = $data['isbn'] ?? null;
        $hasIsbn = Isbn::isValid(is_string($isbn) ? $isbn : null);

        if (self::isGoodsEvenWithIsbn($title, $categories) || preg_match(self::DVD_TITLE, $normalized) === 1) {
            return true;
        }

        if (self::categoriesContainLabels($categories, self::GOODS_SHELVES)
            && (!$hasIsbn || preg_match(self::GOODS_TITLE, $normalized) === 1)) {
            return true;
        }

        return !$hasIsbn
            && preg_match(self::CD_TITLE, $normalized) === 1
            && !self::categoriesContainLabels($categories, self::SPOKEN_CD_SHELVES)
            && preg_match(self::SPOKEN_CD_TITLE, $normalized) !== 1;
    }

    public static function titleLooksLikeGameOrToy(?string $title): bool
    {
        if ($title === null) {
            return false;
        }
        $normalized = self::normalizeText($title);

        return array_any(self::GAME_OR_TOY_PATTERNS, fn (string $pattern): bool => preg_match($pattern, $normalized) === 1);
    }

    /**
     * Card decks and notebooks carry real ISBNs. The title alone is not enough:
     * Camus and Sparks both wrote an "Užrašų knygelė".
     */
    private static function isGoodsEvenWithIsbn(string $title, mixed $categories): bool
    {
        return self::categoriesContainKeywords($categories, [self::TAROT_CATEGORY])
            || (self::categoriesContainKeywords($categories, [self::STATIONERY_CATEGORY])
                && preg_match(self::NOTEBOOK_TITLE, self::normalizeText($title)) === 1);
    }

    /**
     * @param list<string> $keywords
     */
    private static function categoriesContainKeywords(mixed $categories, array $keywords): bool
    {
        if (!is_array($categories)) {
            return false;
        }
        foreach ($categories as $category) {
            if (!is_string($category)) {
                continue;
            }
            $normalized = self::normalizeText($category);
            foreach ($keywords as $keyword) {
                if (str_contains($normalized, $keyword)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<string> $labels
     */
    private static function categoriesContainLabels(mixed $categories, array $labels): bool
    {
        if (!is_array($categories)) {
            return false;
        }

        return array_any(
            $categories,
            static fn (mixed $category): bool => is_string($category)
                && in_array(self::normalizeText($category), $labels, true),
        );
    }

    private static function normalizeText(string $value): string
    {
        $unescaped = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lowered = mb_strtolower($unescaped, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $lowered) ?? $lowered);
    }
}
