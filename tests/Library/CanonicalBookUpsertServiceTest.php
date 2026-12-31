<?php

declare(strict_types=1);

namespace Tests\Library;

use App\DTO\CanonicalRecord;
use App\Models\Book;
use App\Models\ShopBook;
use App\Repositories\CanonicalBookRepository;
use App\Repositories\DatabaseRow;
use App\Services\Books\CanonicalBookUpsertService;
use App\Support\Database;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class CanonicalBookUpsertServiceTest extends TestCase
{
    private const string ISBN = '9791234567896';
    private const string OTHER_ISBN = '9780306406157';

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    /**
     * @param list<mixed>           $entries
     * @param array<string, string> $expected
     */
    #[DataProvider('isbnLists')]
    public function testStoresEachIsbnWithItsOtherForm(array $entries, array $expected): void
    {
        $bookId = $this->upsert([
            'isbns' => $entries,
        ]);

        self::assertEquals(
            $expected,
            DB::table('book_isbns')->where('book_id', $bookId)->pluck('isbn_type', 'isbn')->all(),
        );
    }

    /**
     * @return iterable<string, array{list<mixed>, array<array-key, string>}>
     */
    public static function isbnLists(): iterable
    {
        yield 'thirteen digits' => [[[
            'isbn' => '978-0-306-40615-7',
            'type' => 'ebook',
        ]], [
            '9780306406157' => 'ebook',
            '0306406152' => 'isbn10',
        ]];
        yield 'ten digits' => [['0306406152'], [
            '0306406152' => 'unknown',
            '9780306406157' => 'isbn13',
        ]];
        yield 'no ten-digit form' => [[self::ISBN], [
            self::ISBN => 'unknown',
        ]];
        yield 'blank type' => [[[
            'isbn' => self::ISBN,
            'type' => '',
        ]], [
            self::ISBN => 'unknown',
        ]];
        yield 'blank isbn' => [['', self::ISBN], [
            self::ISBN => 'unknown',
        ]];
        yield 'a mistyped short form does not change the type' => [[
            [
                'isbn' => '9780306406157',
                'type' => 'ebook',
            ],
            '0306406150',
        ], [
            '9780306406157' => 'ebook',
            '0306406152' => 'isbn10',
            '0306406150' => 'unknown',
        ]];
        yield 'the first mention sets the type' => [[
            [
                'isbn' => self::ISBN,
                'type' => 'ebook',
            ],
            [
                'isbn' => self::ISBN,
                'type' => 'audio',
            ],
        ], [
            self::ISBN => 'ebook',
        ]];
    }

    public function testNewBookKeepsItsSourceSeriesAndTexts(): void
    {
        $subjects = ['Romanas "Altorių šešėly"', 'a\b'];

        $row = $this->book($this->upsert([
            'series' => '  Lietuvių klasika ',
            'publisher' => '   ',
            'subjects' => $subjects,
        ]));

        self::assertSame('shop_inferred', $row->string('data_source'));
        self::assertFalse($row->bool('upcoming_release'));
        self::assertNull($row->nullableInt('publisher_id'));
        self::assertSame(
            'Lietuvių klasika',
            DB::table('series')->where('id', $row->int('series_id'))->value('title'),
        );
        self::assertSame(
            $subjects,
            json_decode(DatabaseRow::from(DB::selectOne(
                'select array_to_json(subjects) as subjects from books where id = ?',
                [$row->int('id')],
            ))->string('subjects')),
        );
    }

    public function testAnUpcomingReleaseIsStoredAsOne(): void
    {
        self::assertTrue($this->book($this->upsert([
            'upcoming_release' => true,
        ]))->bool('upcoming_release'));
    }

    /**
     * @param array<string, string> $incoming
     */
    #[DataProvider('sources')]
    public function testOnlyTheNationalLibraryTakesOverAShopInferredBook(
        string $current,
        array $incoming,
        string $expectedSource,
        ?string $expectedCode,
    ): void {
        $bookId = $this->upsert([
            'data_source' => $current,
            'isbns' => [self::ISBN],
        ]);

        self::assertSame($bookId, $this->upsert([
            'title' => 'Naujas',
            'isbns' => [self::ISBN],
            ...$incoming,
        ]));

        $row = $this->book($bookId);
        self::assertSame('Naujas', $row->string('title'));
        self::assertSame($expectedSource, $row->string('data_source'));
        self::assertSame($expectedCode, $row->nullableString('libis_code'));
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string, string|null}>
     */
    public static function sources(): iterable
    {
        $library = [
            'data_source' => 'ibiblioteka',
            'libis_code' => 'TEST-LIBIS-1',
        ];
        yield 'library over shop' => ['shop_inferred', $library, 'ibiblioteka', 'TEST-LIBIS-1'];
        yield 'library over manual' => ['manual', $library, 'manual', 'TEST-LIBIS-1'];
        yield 'shop over shop' => ['shop_inferred', [
            'data_source' => 'shop_inferred',
        ], 'shop_inferred', null];
        yield 'shop over manual' => ['manual', [
            'data_source' => 'shop_inferred',
        ], 'manual', null];
    }

    /**
     * @param list<array<string, string>> $authors
     * @param list<string>                $expected
     */
    #[DataProvider('takeovers')]
    public function testOnlyTheLibrarysAuthorsReplaceTheShopsOnes(string $current, string $source, array $authors, array $expected): void
    {
        $shopAuthor = [
            'name' => 'Agata Kristi',
        ];
        $bookId = $this->upsert([
            'data_source' => $current,
            'isbns' => [self::ISBN],
            'authors' => [$shopAuthor],
        ]);

        $this->upsert([
            'data_source' => $source,
            'libis_code' => 'TEST-LIBIS-1',
            'isbns' => [self::ISBN],
            'authors' => $authors,
        ]);

        self::assertSame($expected, array_column($this->authors($bookId), 'name'));
    }

    /**
     * @return iterable<string, array{string, string, list<array<string, string>>, list<string>}>
     */
    public static function takeovers(): iterable
    {
        $christie = [
            'name' => 'Bandytoja, Agatha',
            'position' => '1',
        ];
        yield 'library names an author' => ['shop_inferred', 'ibiblioteka', [$christie], ['Bandytoja, Agatha']];
        yield 'library names nobody' => ['shop_inferred', 'ibiblioteka', [], ['Agata Kristi']];
        yield 'book is not from a shop' => ['manual', 'ibiblioteka', [$christie], ['Agata Kristi', 'Bandytoja, Agatha']];
        yield 'record is from a shop' => ['shop_inferred', 'shop_inferred', [$christie], ['Agata Kristi', 'Bandytoja, Agatha']];
    }

    public function testALibraryRecordTakesOverTheShopBooksCanonicalThatOwnsItsIsbn(): void
    {
        $libraryId = $this->upsert([
            'data_source' => 'ibiblioteka',
            'libis_code' => 'TEST-LIBIS-1',
        ]);
        $inferredId = $this->upsert([
            'isbns' => [self::ISBN],
        ]);
        $shopBookId = $this->linkedShopBook($inferredId);

        self::assertSame($libraryId, $this->upsert([
            'title' => 'Bibliotekos knyga',
            'data_source' => 'ibiblioteka',
            'libis_code' => 'TEST-LIBIS-1',
            'isbns' => [self::ISBN],
        ]));

        self::assertSame('Bibliotekos knyga', $this->book($libraryId)->string('title'));
        self::assertSame($libraryId, DB::table('book_isbns')->where('isbn', self::ISBN)->value('book_id'));
        self::assertSame($libraryId, DB::table('shop_books')->where('id', $shopBookId)->value('book_id'));
        self::assertFalse(DB::table('books')->where('id', $inferredId)->exists());
    }

    public function testAManualBookGivesUpItsIsbnButIsNotDeleted(): void
    {
        $libraryId = $this->upsert([
            'data_source' => 'ibiblioteka',
            'libis_code' => 'TEST-LIBIS-1',
        ]);
        $manualId = $this->upsert([
            'data_source' => 'manual',
            'isbns' => [self::ISBN],
        ]);

        self::assertSame($libraryId, $this->upsert([
            'libis_code' => 'TEST-LIBIS-1',
            'isbns' => [self::ISBN],
        ]));
        self::assertTrue(DB::table('books')->where('id', $manualId)->exists());
    }

    /**
     * @param list<string> $claimed
     */
    #[DataProvider('claimsOnAnotherRecordsIsbn')]
    public function testAnIsbnSharedByTwoLibraryRecordsStaysWithItsOwner(string $owned, array $claimed): void
    {
        $firstId = $this->upsert([
            'libis_code' => 'TEST-LIBIS-1',
        ]);
        $ownerId = $this->upsert([
            'title' => 'Savininkas',
            'libis_code' => 'TEST-LIBIS-2',
        ]);
        new CanonicalBookRepository()->assignIsbn($ownerId, $owned, 'unknown');
        $shopBookId = $this->linkedShopBook($ownerId, $owned);

        self::assertSame($firstId, $this->upsert([
            'title' => 'Naujas',
            'libis_code' => 'TEST-LIBIS-1',
            'isbns' => $claimed,
        ]));

        self::assertSame('Naujas', $this->book($firstId)->string('title'));
        self::assertSame('Savininkas', $this->book($ownerId)->string('title'));
        self::assertSame([$owned], DB::table('book_isbns')->where('book_id', $ownerId)->pluck('isbn')->all());
        self::assertSame(
            in_array(self::ISBN, $claimed, true) && $owned !== self::ISBN ? [self::ISBN] : [],
            DB::table('book_isbns')->where('book_id', $firstId)->pluck('isbn')->all(),
        );
        self::assertSame($ownerId, DB::table('shop_books')->where('id', $shopBookId)->value('book_id'));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function claimsOnAnotherRecordsIsbn(): iterable
    {
        yield 'its only isbn' => [self::ISBN, [self::ISBN]];
        yield 'one of two' => [self::OTHER_ISBN, [self::ISBN, self::OTHER_ISBN]];
        yield 'the other form' => ['0306406152', [self::OTHER_ISBN]];
    }

    public function testAnIsbnTakesAlongTheListingThatWritesItInTheOtherForm(): void
    {
        $libraryId = $this->upsert([
            'libis_code' => 'TEST-LIBIS-1',
        ]);
        $inferredId = $this->upsert([
            'data_source' => 'shop_inferred',
        ]);
        $books = new CanonicalBookRepository();
        $books->assignIsbn($libraryId, '0306406152', 'isbn10');
        $books->assignIsbn($inferredId, self::OTHER_ISBN, 'unknown');

        $shopBookId = $this->linkedShopBook($inferredId, '0306406152');
        $unrelatedId = $this->linkedShopBook($inferredId, self::ISBN);

        $books->assignIsbn($libraryId, self::OTHER_ISBN, 'isbn13');

        self::assertSame($libraryId, DB::table('shop_books')->where('id', $shopBookId)->value('book_id'));
        self::assertSame($inferredId, DB::table('shop_books')->where('id', $unrelatedId)->value('book_id'));
    }

    #[DataProvider('volumeCitations')]
    public function testAVolumeTakesOverTheShopsBookAndCompletesItselfFromItsWork(
        string $workTitle,
        string $citation,
        string $expected,
    ): void {
        $this->upsert([
            'title' => $workTitle,
            'data_source' => 'ibiblioteka',
            'libis_code' => 'TEST-WORK',
            'authors' => [[
                'name' => 'Testinis, Teodoras',
            ]],
        ]);
        $inferredId = $this->upsert([
            'isbns' => [self::ISBN],
        ]);

        $volume = [
            'title' => $citation,
            'volume_citation' => $citation,
            'data_source' => 'ibiblioteka',
            'libis_code' => 'TEST-VOLUME-5',
            'parent_libis_code' => 'TEST-WORK',
            'parent_record_code' => 'TEST-STALE',
            'isbns' => [self::ISBN],
            'authors' => [[
                'name' => 'Testinė, Reda',
            ]],
        ];
        self::assertSame($inferredId, $this->upsert($volume));
        self::assertSame($inferredId, $this->upsert($volume));

        $book = $this->book($inferredId);
        self::assertSame($expected, $book->string('title'));
        self::assertSame('ibiblioteka', $book->string('data_source'));
        self::assertSame('TEST-VOLUME-5', $book->string('libis_code'));
        self::assertEqualsCanonicalizing(
            [['Testinis, Teodoras', 0], ['Testinė, Reda', 1]],
            array_map(static fn (array $author): array => [$author['name'], $author['position']], $this->authors($inferredId)),
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function volumeCitations(): iterable
    {
        yield 'after the author' => ['Istorija', 'Istorija, Teodoras (1784–1864). Istorija, T. 5', 'Istorija, T. 5'];
        yield 'without an author' => ['Lietuvos balsai', 'Lietuvos balsai, 2 diskas', 'Lietuvos balsai, 2 diskas'];
        yield 'a title that only starts the same' => ['Istorija', 'Testinis, T. Istorija ir mitai, T. 5', 'Testinis, T. Istorija ir mitai, T. 5'];
        yield 'another title' => ['Kita', 'Testinis, T. Istorija, T. 5', 'Testinis, T. Istorija, T. 5'];
    }

    public function testAVolumeCreditsTheAuthorsOfItsWorkOnce(): void
    {
        $author = [
            'name' => 'Testinis, Teodoras',
        ];
        $this->upsert([
            'libis_code' => 'TEST-WORK',
            'authors' => [$author],
        ]);

        $volumeId = $this->upsert([
            'libis_code' => 'TEST-VOLUME-5',
            'parent_libis_code' => 'TEST-WORK',
            'authors' => [$author, $author + [
                'role' => 'translator',
                'position' => 3,
            ]],
        ]);

        self::assertSame(
            [['author', 0], ['translator', 3]],
            array_map(static fn (array $credit): array => [$credit['role'], $credit['position']], $this->authors($volumeId)),
        );
    }

    public function testAWorkWithItsOwnRecordWinsOverOneMergedUnderTheSameCode(): void
    {
        $workId = $this->upsert([
            'libis_code' => 'TEST-WORK',
            'authors' => [[
                'name' => 'Testinis, Teodoras',
            ]],
        ]);
        new CanonicalBookRepository()->keepMergedLibisCode($this->upsert([]), 'TEST-WORK');

        $volumeId = $this->upsert([
            'libis_code' => 'TEST-VOLUME-5',
            'parent_libis_code' => 'TEST-WORK',
        ]);

        self::assertSame($this->authors($workId), $this->authors($volumeId));
    }

    public function testAVolumeOfAnUnknownWorkKeepsItsCitationAsTheTitle(): void
    {
        $bookId = $this->upsert([
            'title' => 'Testinis, T. Istorija, T. 5',
            'volume_citation' => 'Testinis, T. Istorija, T. 5',
            'libis_code' => 'TEST-VOLUME-5',
            'parent_libis_code' => 'TEST-MISSING',
        ]);

        self::assertSame('Testinis, T. Istorija, T. 5', $this->book($bookId)->string('title'));
    }

    public function testAVolumeFindsItsWorkAfterTheIsbnMergedTheWorkIntoAnotherEdition(): void
    {
        $citation = 'Testinis, T. Istorija, T. 5';
        $volume = [
            'title' => $citation,
            'volume_citation' => $citation,
            'data_source' => 'ibiblioteka',
            'libis_code' => 'TEST-VOLUME-5',
            'parent_libis_code' => 'TEST-WORK',
        ];
        $volumeId = $this->upsert($volume);
        $editionId = $this->upsert([
            'title' => 'Istorija',
            'libis_code' => 'TEST-EDITION',
            'isbns' => [self::ISBN],
            'authors' => [[
                'name' => 'Testinis, Teodoras',
            ]],
        ]);
        foreach (['TEST-WORK', 'TEST-LATER-RECORD'] as $code) {
            self::assertSame($editionId, $this->upsert([
                'title' => 'Istorija',
                'libis_code' => $code,
                'isbns' => [self::ISBN],
            ]));
        }

        self::assertSame($volumeId, $this->upsert($volume));

        self::assertSame('Istorija, T. 5', $this->book($volumeId)->string('title'));
        self::assertSame(['Testinis, Teodoras'], array_column($this->authors($volumeId), 'name'));
        self::assertSame('TEST-EDITION', $this->book($editionId)->string('libis_code'));
    }

    public function testAVolumeTakesTheAuthorsOfAWorkOnlyItsCatalogueRecordNames(): void
    {
        $this->upsert([
            'title' => 'Istorija',
            'libis_code' => 'TEST-WORK',
            'authors' => [[
                'name' => 'Testinis, Teodoras',
            ]],
        ]);

        $volumeId = $this->upsert([
            'title' => 'Vytauto valdymas',
            'libis_code' => 'TEST-VOLUME-6',
            'parent_libis_code' => null,
            'parent_record_code' => 'TEST-WORK',
        ]);

        self::assertSame('Vytauto valdymas', $this->book($volumeId)->string('title'));
        self::assertSame(['Testinis, Teodoras'], array_column($this->authors($volumeId), 'name'));
    }

    public function testACitationDoesNotReplaceTheTitleALibraryVolumeAlreadyHas(): void
    {
        $this->upsert([
            'title' => 'Istorija',
            'libis_code' => 'TEST-WORK',
        ]);
        $volume = [
            'data_source' => 'ibiblioteka',
            'libis_code' => 'TEST-VOLUME-6',
            'parent_libis_code' => 'TEST-WORK',
        ];
        $volumeId = $this->upsert($volume + [
            'title' => 'Vytauto valdymas',
        ]);

        self::assertSame($volumeId, $this->upsert($volume + [
            'title' => 'Istorija, T. 6',
            'volume_citation' => 'Istorija, T. 6',
        ]));

        self::assertSame('Vytauto valdymas', $this->book($volumeId)->string('title'));
    }

    public function testAVolumeListingTheIsbnOfItsWholeWorkDoesNotOverwriteTheWork(): void
    {
        $workId = $this->upsert([
            'title' => 'Istorija',
            'libis_code' => 'TEST-WORK',
            'isbns' => [self::ISBN],
        ]);

        $volumeId = $this->upsert([
            'title' => 'Istorija, T. 1',
            'libis_code' => 'TEST-VOLUME-1',
            'parent_libis_code' => 'TEST-WORK',
            'isbns' => [self::ISBN, self::OTHER_ISBN],
        ]);

        self::assertNotSame($workId, $volumeId);
        self::assertSame('Istorija', $this->book($workId)->string('title'));
        self::assertSame($workId, DB::table('book_isbns')->where('isbn', self::ISBN)->value('book_id'));
        self::assertSame($volumeId, DB::table('book_isbns')->where('isbn', self::OTHER_ISBN)->value('book_id'));
    }

    public function testAnotherBookUnderTheSameIsbnStaysApart(): void
    {
        $first = [
            'title' => 'Grožis lyg žaizda',
            'libis_code' => 'TEST-LIBIS-1',
            'isbns' => [self::ISBN],
            'authors' => [[
                'name' => 'Kurniawan, Eka',
            ]],
        ];
        $second = [
            'title' => 'Užeina kartą arklys į barą',
            'libis_code' => 'TEST-LIBIS-2',
            'isbns' => [self::ISBN],
            'authors' => [[
                'name' => 'Grossman, David',
            ]],
        ];
        $firstId = $this->upsert($first);
        $secondId = $this->upsert($second);

        self::assertNotSame($firstId, $secondId);
        self::assertSame($firstId, $this->upsert($first));
        self::assertSame($secondId, $this->upsert($second));
        self::assertSame('Grožis lyg žaizda', $this->book($firstId)->string('title'));
        self::assertSame(['Kurniawan, Eka'], array_column($this->authors($firstId), 'name'));
        self::assertSame(['Grossman, David'], array_column($this->authors($secondId), 'name'));
        self::assertSame($firstId, DB::table('book_isbns')->where('isbn', self::ISBN)->value('book_id'));
    }

    public function testARecordRewrittenByTheLibraryKeepsItsBook(): void
    {
        $bookId = $this->upsert([
            'title' => 'Grožis lyg žaizda',
            'libis_code' => 'TEST-LIBIS-1',
            'isbns' => [self::ISBN],
            'authors' => [[
                'name' => 'Kurniawan, Eka',
            ]],
        ]);

        self::assertSame($bookId, $this->upsert([
            'title' => 'Užeina kartą arklys į barą',
            'libis_code' => 'TEST-LIBIS-1',
            'isbns' => [self::ISBN],
            'authors' => [[
                'name' => 'Grossman, David',
            ]],
        ]));
    }

    public function testAShopsRecordOfAnotherBookStillFollowsTheIsbn(): void
    {
        $bookId = $this->upsert([
            'title' => 'Grožis lyg žaizda',
            'libis_code' => 'TEST-LIBIS-1',
            'isbns' => [self::ISBN],
            'authors' => [[
                'name' => 'Kurniawan, Eka',
            ]],
        ]);

        self::assertSame($bookId, $this->upsert([
            'title' => 'Visai kita knyga',
            'isbns' => [self::ISBN],
            'authors' => [[
                'name' => 'Grossman, David',
            ]],
        ]));
    }

    public function testAShopBookFollowsItsIsbnToAnotherCanonical(): void
    {
        $firstId = $this->upsert([
            'isbns' => [self::ISBN],
        ]);
        $secondId = $this->upsert([
            'isbns' => [self::OTHER_ISBN],
        ]);
        $shopBookIds = [
            $firstId => $this->linkedShopBook($firstId, self::ISBN),
            $secondId => $this->linkedShopBook($secondId, self::OTHER_ISBN),
        ];

        $ownerId = $this->upsert([
            'isbns' => [self::ISBN, self::OTHER_ISBN],
        ]);

        self::assertContains($ownerId, [$firstId, $secondId]);
        foreach ($shopBookIds as $shopBookId) {
            self::assertSame($ownerId, DB::table('shop_books')->where('id', $shopBookId)->value('book_id'));
        }
    }

    public function testAShopBookWithAnotherIsbnStaysWhenOneMovesAway(): void
    {
        $firstId = $this->upsert([
            'libis_code' => 'TEST-LIBIS-1',
            'isbns' => [self::ISBN],
        ]);
        $shopBookId = $this->linkedShopBook($firstId, self::OTHER_ISBN);

        new CanonicalBookRepository()->assignIsbn($this->upsert([
            'libis_code' => 'TEST-LIBIS-2',
        ]), self::ISBN, 'unknown');

        self::assertSame($firstId, DB::table('shop_books')->where('id', $shopBookId)->value('book_id'));
    }

    public function testAnUpdateFillsAMissingPublisherButKeepsAKnownOneAndTheLibraryCode(): void
    {
        $bookId = $this->upsert([
            'libis_code' => 'TEST-LIBIS-1',
            'isbns' => [self::ISBN],
        ]);

        foreach (['Pirmoji leidykla', 'Antroji leidykla'] as $publisher) {
            $this->upsert([
                'publisher' => $publisher,
                'libis_code' => 'TEST-LIBIS-2',
                'isbns' => [self::ISBN],
            ]);
            $row = $this->book($bookId);

            self::assertSame('TEST-LIBIS-1', $row->string('libis_code'));
            self::assertSame(
                'Pirmoji leidykla',
                DB::table('publishers')->where('id', $row->int('publisher_id'))->value('name'),
            );
        }
    }

    public function testAShopsRecordOfALibraryBookKeepsNoMergedCode(): void
    {
        $bookId = $this->upsert([
            'libis_code' => 'TEST-LIBIS-1',
            'isbns' => [self::ISBN],
        ]);

        self::assertSame($bookId, $this->upsert([
            'isbns' => [self::ISBN],
        ]));
        self::assertFalse(DB::table('book_merged_libis_codes')->where('book_id', $bookId)->exists());
    }

    public function testTheLibrarysRecordIsKept(): void
    {
        $bookId = $this->upsert([
            'unimarc' => '010  $a978-609',
        ]);

        self::assertSame('010  $a978-609', DB::table('book_library_records')->where('book_id', $bookId)->value('unimarc'));
    }

    public function testAnAbsorbedBookBringsAllItsIsbns(): void
    {
        $libraryId = $this->upsert([
            'data_source' => 'ibiblioteka',
            'libis_code' => 'TEST-LIBIS-1',
        ]);
        $this->upsert([
            'isbns' => [self::ISBN, '9791032305690'],
        ]);

        $this->upsert([
            'data_source' => 'ibiblioteka',
            'libis_code' => 'TEST-LIBIS-1',
            'isbns' => [self::ISBN],
        ]);

        self::assertSame($libraryId, DB::table('book_isbns')->where('isbn', '9791032305690')->value('book_id'));
    }

    public function testAShortIsbnTakesAlongTheListingThatWritesTheLongOne(): void
    {
        $formerId = $this->upsert([]);
        $books = new CanonicalBookRepository();
        $books->assignIsbn($formerId, '0306406152', 'isbn10');

        $shopBookId = $this->linkedShopBook($formerId, self::OTHER_ISBN);
        $bookId = $this->upsert([]);

        $books->assignIsbn($bookId, '0306406152', 'isbn10');

        self::assertSame($bookId, DB::table('shop_books')->where('id', $shopBookId)->value('book_id'));
    }

    public function testAnAssignedIsbnLeavesTheBookThatHadIt(): void
    {
        $this->upsert([
            'isbns' => [self::ISBN],
        ]);
        $bookId = $this->upsert([]);

        new CanonicalBookRepository()->assignIsbn($bookId, self::ISBN, 'ebook');

        self::assertSame($bookId, DB::table('book_isbns')->where('isbn', self::ISBN)->value('book_id'));
    }

    public function testOnlyTextIsStoredInATextColumn(): void
    {
        $bookId = new CanonicalBookRepository()->create([
            'title' => 'Knyga',
            'data_source' => 'manual',
            'subjects' => ['Romanai', 7, 'Poezija'],
        ]);

        self::assertSame(['Romanai', 'Poezija'], Book::query()->findOrFail($bookId)->getAttribute('subjects'));
    }

    public function testBlankAuthorsAndTextsAreLeftOutOfARecord(): void
    {
        $record = CanonicalRecord::from([
            'authors' => ['junk', [
                'name' => ' ',
            ], [
                'name' => ' Testinis, Jonas ',
            ]],
            'subjects' => [7, ' ', ' Romanai '],
        ]);

        self::assertSame(['Romanai'], $record->columns['subjects']);
        self::assertSame([0], array_keys($record->authors));
        self::assertSame('Testinis, Jonas', $record->authors[0]->name);
    }

    public function testAnAuthorsCodeCountsMoreThanTheName(): void
    {
        $coded = [
            'name' => 'Testinis, Jonas',
            'libis_code' => 'TEST-AUTHOR-1',
        ];
        $this->upsert([
            'authors' => [$coded, [
                'name' => 'Testinis, Petras',
            ]],
        ]);

        $bookId = $this->upsert([
            'authors' => [[
                ...$coded,
                'name' => 'Testinis, Petras',
            ]],
        ]);

        self::assertSame(['Testinis, Jonas'], array_column($this->authors($bookId), 'name'));
    }

    public function testANewAuthorIsStoredNormalised(): void
    {
        $bookId = $this->upsert([
            'authors' => [[
                'name' => ' ŽEMAITĖ TESTINĖ , ',
            ]],
        ]);

        self::assertEquals([[
            'name' => 'ŽEMAITĖ TESTINĖ ,',
            'normalized_name' => 'žemaitė testinė',
            'libis_code' => null,
            'role' => 'author',
            'position' => 0,
        ]], $this->authors($bookId));
    }

    public function testAnAuthorIsRecognisedByNameAndThenByLibraryCode(): void
    {
        $author = [
            'name' => 'Testinis, Jonas',
        ];
        $first = $this->upsert([
            'authors' => [$author],
        ]);
        $second = $this->upsert([
            'authors' => [[
                'name' => 'testinis jonas',
                'libis_code' => 'TEST-AUTHOR-1',
            ]],
        ]);
        $third = $this->upsert([
            'authors' => [[
                'name' => 'Visai kita rašyba',
                'libis_code' => 'TEST-AUTHOR-1',
            ]],
        ]);

        foreach ([$first, $second, $third] as $bookId) {
            self::assertEquals([[
                'name' => 'Testinis, Jonas',
                'normalized_name' => 'testinis jonas',
                'libis_code' => 'TEST-AUTHOR-1',
                'role' => 'author',
                'position' => 0,
            ]], $this->authors($bookId));
        }
    }

    public function testAReorderedAuthorMovesOnlyInTheUpdatedBook(): void
    {
        $author = static fn (int $position): array => [[
            'name' => 'Testinis, Jonas',
            'position' => $position,
        ]];
        $other = $this->upsert([
            'authors' => $author(1),
        ]);
        $bookId = $this->upsert([
            'isbns' => [self::ISBN],
            'authors' => $author(2),
        ]);

        $this->upsert([
            'isbns' => [self::ISBN],
            'authors' => $author(3),
        ]);

        self::assertSame([3], array_column($this->authors($bookId), 'position'));
        self::assertSame([1], array_column($this->authors($other), 'position'));
    }

    /**
     * @param array<string, mixed> $item
     */
    private function upsert(array $item): int
    {
        return new CanonicalBookUpsertService()->upsert($item + [
            'title' => 'Knyga',
            'data_source' => 'shop_inferred',
        ]);
    }

    private function linkedShopBook(int $bookId, ?string $isbn = null): int
    {
        DB::table('shops')->insertOrIgnore([
            'name' => 'canonical-book-test',
            'base_url' => 'https://canonical-book.test',
        ]);

        return ShopBook::forceCreate([
            'shop_id' => DB::table('shops')->where('name', 'canonical-book-test')->value('id'),
            'url' => "https://canonical-book.test/{$bookId}/{$isbn}",
            'title' => 'Knyga',
            'isbn' => $isbn,
            'book_id' => $bookId,
        ])->id;
    }

    private function book(int $id): DatabaseRow
    {
        return DatabaseRow::from(DB::table('books')->where('id', $id)->first());
    }

    /**
     * @return list<array<mixed>>
     */
    private function authors(int $bookId): array
    {
        return array_values(DB::table('book_authors')
            ->join('authors', 'authors.id', '=', 'book_authors.author_id')
            ->where('book_id', $bookId)
            ->orderBy('position')
            ->get(['name', 'normalized_name', 'libis_code', 'role', 'position'])
            ->map(static fn (object $row): array => get_object_vars($row))
            ->all());
    }
}
