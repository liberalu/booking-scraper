<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Support\BookClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BookClassifierTest extends TestCase
{
    private const string ISBN = '9786090901595';
    private const array SIGNALS = [
        'book_categories',
        'valid_isbn',
        'author_present',
        'book_metadata',
        'game_toy_title',
        'non_book_categories',
    ];

    /**
     * @return iterable<string, array{array<string, mixed>, list<int>, int, bool, bool, 5?: string}>
     */
    public static function products(): iterable
    {
        $book = [
            'categories' => ['Grožinė literatūra'],
        ];
        $toys = [
            'categories' => ['Žaislai'],
        ];
        $isbn = [
            'isbn' => self::ISBN,
        ];
        $author = [
            'author' => 'Vardenis Pavardenis',
        ];
        $pages = [
            'pages' => 120,
        ];
        $title = [
            'title' => 'Pavadinimas',
        ];
        $game = [
            'title' => 'Stalo žaidimas',
        ];

        yield 'title only' => [$title, [0, 0, 0, 0, 0, 0], 0, false, false];
        yield 'book category' => [$title + $book, [3, 0, 0, 0, 0, 0], 3, true, true];
        yield 'valid isbn' => [$title + $isbn, [0, 3, 0, 0, 0, 0], 3, true, true];
        yield 'invalid isbn' => [$title + [
            'isbn' => '123',
        ], [0, 0, 0, 0, 0, 0], 0, false, false];
        yield 'author' => [$title + $author, [0, 0, 2, 0, 0, 0], 2, false, false];
        yield 'metadata' => [$title + $pages, [0, 0, 0, 2, 0, 0], 2, false, false];
        yield 'author and metadata' => [$title + $author + $pages, [0, 0, 2, 2, 0, 0], 4, true, true];
        yield 'blank author' => [$title + $pages + [
            'author' => '  ',
        ], [0, 0, 0, 2, 0, 0], 2, false, false];
        yield 'empty metadata' => [$title + $author + [
            'pages' => null,
            'format' => '',
        ], [0, 0, 2, 0, 0, 0], 2, false, false];
        yield 'toy category' => [$title + $toys, [0, 0, 0, 0, 0, -4], -4, false, false, 'blocked_non_book_category'];
        yield 'toy category with metadata' => [$title + $toys + $pages, [0, 0, 0, 2, 0, -4], -2, false, false, 'blocked_non_book_category'];
        yield 'toy and book categories' => [$title + [
            'categories' => ['Žaislai', 'Grožinė literatūra'],
        ], [3, 0, 0, 0, 0, -4], -1, false, true];
        yield 'toy category with isbn' => [$title + $toys + $isbn, [0, 3, 0, 0, 0, -4], -1, false, true];
        yield 'toy category with author' => [$title + $toys + $author, [0, 0, 2, 0, 0, -4], -2, false, false];
        yield 'toy category on a full book' => [$title + $toys + $isbn + $author + $pages, [0, 3, 2, 2, 0, -4], 3, true, true];
        // vaga gives its phone holders and mugs a brand as the author, a hard cover and one page.
        foreach (['Viskas namams', 'Jaukiems namams', 'Šventinė atributika'] as $label) {
            $household = [
                'categories' => [$label],
            ];
            yield "{$label}: goods with a brand as author" => [$title + $household + $author + $pages, [0, 0, 2, 2, 0, -4], 0, false, true];
            yield "{$label}: a full book" => [$title + $household + $isbn + $author + $pages, [0, 3, 2, 2, 0, -4], 3, true, true];
        }
        $stationery = [
            'categories' => ['Darbo knygos ir kalendoriai'],
        ];
        $tarot = [
            'categories' => ['Taro ir Orakulo kortos'],
        ];
        $full = $isbn + $author + $pages;
        yield 'stationery without isbn' => [$title + $stationery + $author + $pages, [0, 0, 2, 2, 0, -4], 0, false, true];
        yield 'stationery with a barcode for an isbn' => [$title + $stationery + $author + $pages + [
            'isbn' => '4771275504024',
        ], [0, 0, 2, 2, 0, -4], 0, false, true];
        yield 'stationery with a book isbn' => [$title + $stationery + $isbn, [0, 3, 0, 0, 0, 0], 3, true, true];
        yield 'tarot deck with every signal' => [$title + $tarot + $full, [0, 3, 2, 2, 0, -4], 3, false, true, 'blocked_goods_with_isbn'];
        foreach (['Užrašinė. Slapta meilė', ' UŽRAŠŲ KNYGELĖ, MIDI'] as $notebook) {
            $name = [
                'title' => $notebook,
            ];
            yield "{$notebook}: on the stationery shelf" => [$name + $stationery + $full, [0, 3, 2, 2, 0, -4], 3, false, true, 'blocked_goods_with_isbn'];
            yield "{$notebook}: a novel by that name" => [$name + $full, [0, 3, 2, 2, 0, 0], 7, true, true];
        }
        yield 'notebook only mentioned in the title' => [[
            'title' => 'Mano užrašinė',
        ] + $stationery + $full, [0, 3, 2, 2, 0, 0], 7, true, true];
        yield 'toy category with every book signal' => [$title + $isbn + $author + $pages + [
            'categories' => ['Grožinė literatūra', 'Žaislai'],
        ], [3, 3, 2, 2, 0, -4], 6, true, true];
        yield 'game title' => [$game, [0, 0, 0, 0, -3, 0], -3, false, false, 'blocked_game_toy_title'];
        yield 'game title in a toy category' => [$game + $toys, [0, 0, 0, 0, -3, -4], -7, false, false, 'blocked_non_book_category'];
        yield 'game title with author' => [$game + $author, [0, 0, 2, 0, -3, 0], -1, false, false, 'blocked_game_toy_title'];
        yield 'game title in a book category' => [$game + $book, [3, 0, 0, 0, -3, 0], 0, false, true];
        yield 'game title with isbn' => [$game + $isbn, [0, 3, 0, 0, -3, 0], 0, false, true];
        yield 'game title with metadata' => [$game + $pages, [0, 0, 0, 2, -3, 0], -1, false, false];
        yield 'game title on a full book' => [$game + $book + $isbn + $author + $pages, [3, 3, 2, 2, -3, 0], 7, true, true];
    }

    /**
     * @param array<string, mixed> $data
     * @param list<int> $points
     */
    #[DataProvider('products')]
    public function testScoresAProduct(
        array $data,
        array $points,
        int $score,
        bool $isBook,
        bool $hasPrimary,
        ?string $blockedBy = null,
    ): void {
        $reasons = [];
        foreach (self::SIGNALS as $index => $key) {
            $reasons[] = [
                'key' => $key,
                'points' => $points[$index],
            ];
        }
        if ($blockedBy !== null) {
            $reasons[] = [
                'key' => $blockedBy,
                'points' => 0,
            ];
        }

        self::assertSame([
            'score' => $score,
            'is_book_product' => $isBook,
            'reasons' => $reasons,
            'has_primary_book_signal' => $hasPrimary,
        ], BookClassifier::classify($data));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function untitled(): iterable
    {
        yield 'missing' => [[]];
        yield 'empty' => [[
            'title' => '',
        ]];
        yield 'blank' => [[
            'title' => "  \t",
        ]];
        yield 'not a string' => [[
            'title' => 7,
        ]];
    }

    /**
     * @param array<string, mixed> $title
     */
    #[DataProvider('untitled')]
    public function testAProductWithoutATitleIsNeverABook(array $title): void
    {
        self::assertSame([
            'score' => 0,
            'is_book_product' => false,
            'reasons' => [[
                'key' => 'no_title',
                'points' => 0,
            ]],
            'has_primary_book_signal' => false,
        ], BookClassifier::classify($title + [
            'isbn' => self::ISBN,
            'author' => 'Vardenis Pavardenis',
            'pages' => 120,
        ]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function metadataFields(): iterable
    {
        foreach (['pages', 'cover_type', 'year', 'translator', 'narrator', 'duration', 'format'] as $field) {
            yield $field => [$field];
        }
    }

    #[DataProvider('metadataFields')]
    public function testAnyMetadataFieldCompletesAnAuthor(string $field): void
    {
        self::assertTrue(BookClassifier::classify([
            'title' => 'Pavadinimas',
            'author' => 'Vardenis Pavardenis',
            $field => '1',
        ])['is_book_product']);
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function bookCategories(): iterable
    {
        yield 'exact label' => [['Negrožinė literatūra'], true];
        yield 'surrounded by whitespace' => [[' Grožinė  literatūra '], true];
        yield 'html entities' => [['Gro&zcaron;in&edot; literat&umacr;ra'], true];
        yield 'after a value that is not text' => [[null, 'Audioknygos'], true];
        yield 'label inside a longer category' => [['Lietuvių grožinė literatūra'], false];
        yield 'not a list' => ['Grožinė literatūra', false];
    }

    #[DataProvider('bookCategories')]
    public function testMatchesABookCategoryByItsWholeLabel(mixed $categories, bool $isBook): void
    {
        self::assertSame($isBook, BookClassifier::classify([
            'title' => 'Pavadinimas',
            'categories' => $categories,
        ])['is_book_product']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function listings(): iterable
    {
        yield 'typed as non-book' => [[
            'title' => 'Pavadinimas',
            'isbn' => self::ISBN,
            'type' => 'non_book',
        ], true];
        yield 'toy category' => [[
            'title' => 'Pavadinimas',
            'categories' => ['Žaislai'],
        ], true];
        yield 'album category after a value that is not text' => [[
            'title' => 'Pavadinimas',
            'categories' => [null, 'Nuotraukų ALBUMAI'],
        ], true];
        yield 'game title' => [[
            'title' => 'Dėlionė „Vilnius“',
        ], true];
        yield 'only a title' => [[
            'title' => 'Pavadinimas',
        ], false];
        yield 'no title' => [[], false];
    }

    /**
     * @param array<string, mixed> $card
     */
    #[DataProvider('listings')]
    public function testRejectsAListingOnlyOnEvidence(array $card, bool $rejected): void
    {
        self::assertSame($rejected, BookClassifier::rejectsListing($card));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function types(): iterable
    {
        foreach ([
            'audiobook' => 'audio',
            'audio' => 'audio',
            'Audiobookas' => 'audio',
            'ebook' => 'ebook',
            'e-book' => 'ebook',
            'eknyga' => 'ebook',
            'e-knyga' => 'ebook',
            ' Elektroninė  KNYGA ' => 'ebook',
            'book' => 'book',
            'hardcover' => 'book',
            'paperback' => 'book',
        ] as $format => $type) {
            yield "format {$format}" => [[
                'format' => $format,
            ], $type];
        }
        yield 'format wins over category' => [[
            'format' => 'hardcover',
            'categories' => ['Audioknygos'],
        ], 'book'];
        foreach ([
            'Audioknygos' => 'audio',
            'AUDIOKNYGŲ naujienos' => 'audio',
            'E-knygos' => 'ebook',
            'Eknygos' => 'ebook',
            'Elektroninės knygos' => 'ebook',
        ] as $category => $type) {
            yield "category {$category}" => [[
                'title' => 'Pavadinimas',
                'categories' => [$category],
            ], $type];
        }
        yield 'scored as a book' => [[
            'title' => 'Pavadinimas',
            'format' => 'kieti viršeliai',
            'isbn' => self::ISBN,
        ], 'book'];
        yield 'not scored as a book' => [[
            'title' => 'Pavadinimas',
        ], 'non_book'];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('types')]
    public function testInfersTheType(array $data, string $type): void
    {
        self::assertSame($type, BookClassifier::inferType($data));
    }

    /**
     * @return iterable<string, array{string|null, bool}>
     */
    public static function titles(): iterable
    {
        yield 'board game' => ['STALO ŽAIDIMAS „Alias“', true];
        yield 'card game' => ['  Kortų   žaidimas', true];
        yield 'educational game' => ['Edukacinis žaidimas vaikams', true];
        yield 'jigsaw' => ['Dėlionė 1000 d.', true];
        yield 'puzzle' => ['Ravensburger PUZZLE 500', true];
        yield 'lego' => ['LEGO City', true];
        yield 'toy' => ['Žaislas meškiukas', true];
        yield 'game mentioned later in the title' => ['Didysis stalo žaidimas', false];
        yield 'word containing lego' => ['Alegorija', false];
        yield 'book' => ['Sostų žaidimas', false];
        yield 'empty' => ['', false];
        yield 'null' => [null, false];
    }

    #[DataProvider('titles')]
    public function testRecognisesGameAndToyTitles(?string $title, bool $isGameOrToy): void
    {
        self::assertSame($isGameOrToy, BookClassifier::titleLooksLikeGameOrToy($title));
    }
}
