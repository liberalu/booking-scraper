<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Casts\PostgresTextArray;
use App\Parsers\Ibiblioteka\Parser;
use App\Services\Books\CanonicalBookUpsertService;
use App\Support\Database;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\Support\TestDatabase;
use Tests\Support\Typed;

/**
 * @phpstan-type Golden array{records: list<array{record: string, url: string, fixture: string}>, expected: array{books: list<array<string, mixed>>, isbns: list<list<mixed>>, authors: list<list<mixed>>}}
 */
final class CanonicalBookCharacterisationTest extends TestCase
{
    private const string GOLDEN = __DIR__ . '/../golden/canonical_expected.json';
    private const string FIXTURES = __DIR__ . '/../fixtures/ibiblioteka/canonical';

    #[Group('db')]
    public function testEachFrozenRecordStillWritesTheSameRows(): void
    {
        $golden = $this->golden();

        Database::boot(TestDatabase::dsn());

        DB::beginTransaction();

        try {
            $urls = array_column($golden['records'], 'url');

            DB::delete('delete from books where source_url = any(?)', ['{' . implode(',', $urls) . '}']);

            foreach ($golden['records'] as $record) {
                $path = self::FIXTURES . '/' . $record['fixture'];
                self::assertFileExists($path, "missing frozen record: {$record['fixture']}");

                $parsed = Parser::parseProductPage((string) file_get_contents($path))->fields;
                self::assertSame(
                    'book',
                    $parsed['_emit_as'] ?? null,
                    'the parser stopped tagging this as a canonical book — it would '
                    . 'be stored as a shop_book instead',
                );
                $parsed['source_url'] = $record['url'];

                (new CanonicalBookUpsertService())->upsert($parsed);
            }

            self::assertEquals($golden['expected'], $this->snapshot($urls));
        } finally {
            DB::rollBack();
        }
    }

    #[Group('db')]
    public function testReapplyingARecordIsIdempotent(): void
    {
        $golden = $this->golden();

        Database::boot(TestDatabase::dsn());

        DB::beginTransaction();

        try {
            $urls = array_column($golden['records'], 'url');
            DB::delete('delete from books where source_url = any(?)', ['{' . implode(',', $urls) . '}']);

            foreach ([1, 2] as $_pass) {
                foreach ($golden['records'] as $record) {
                    $parsed = Parser::parseProductPage(
                        (string) file_get_contents(self::FIXTURES . '/' . $record['fixture']),
                    )->fields;
                    $parsed['source_url'] = $record['url'];
                    (new CanonicalBookUpsertService())->upsert($parsed);
                }
            }

            self::assertEquals(
                $golden['expected'],
                $this->snapshot($urls),
                'a second pass changed the rows — the upsert is not idempotent',
            );
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @return array<mixed>
     */
    private function decodeArrays(stdClass $row): array
    {
        $out = (array) $row;
        foreach (['translated_from', 'udc_codes', 'subjects'] as $column) {
            if (is_string($out[$column] ?? null)) {
                $out[$column] = PostgresTextArray::parse($out[$column]);
            }
        }

        return $out;
    }

    /**
     * @param list<string> $urls
     * @return array<string, mixed[][]>
     */
    private function snapshot(array $urls): array
    {
        $array = '{' . implode(',', $urls) . '}';

        return [

            'books' => array_map($this->decodeArrays(...), Typed::rows(DB::select(
                'select b.source_url, b.libis_code, b.data_source, b.title,
                        b.title_full, b.year, b.release_place, b.type, b.format,
                        b.pages, b.duration, b.dimensions, b.language,
                        b.translated_from, b.description, b.cover_url,
                        b.upcoming_release, b.udc_codes, b.subjects, b.audience,
                        b.libis_rating, b.libis_review_count,
                        p.name as publisher, s.title as series
                   from books b
                   left join publishers p on p.id = b.publisher_id
                   left join series s on s.id = b.series_id
                  where b.source_url = any(?) order by b.source_url',
                [$array],
            ))),
            'isbns' => array_map(static fn (stdClass $r): array => array_values((array) $r), Typed::rows(DB::select(
                'select b.source_url, i.isbn, i.isbn_type from book_isbns i
                   join books b on b.id = i.book_id
                  where b.source_url = any(?) order by b.source_url, i.isbn',
                [$array],
            ))),
            'authors' => array_map(static fn (stdClass $r): array => array_values((array) $r), Typed::rows(DB::select(
                'select b.source_url, a.name, a.normalized_name,
                        a.libis_code as author_libis, ba.role, ba.position
                   from book_authors ba
                   join books b on b.id = ba.book_id
                   join authors a on a.id = ba.author_id
                  where b.source_url = any(?)
                  order by b.source_url, ba.position, a.name, ba.role',
                [$array],
            ))),
        ];
    }

    /**
     * @return Golden
     */
    private function golden(): array
    {
        self::assertFileExists(self::GOLDEN, 'run `make canonical-diff FREEZE=1` first');

        /** @var Golden $golden */
        $golden = Typed::json(Typed::file(self::GOLDEN));

        // Python read a language code the API does not send, so the frozen rows have null.
        $languages = [
            '2097094' => 'lenkų',
            '2113082' => 'vokiečių',
            '2126803' => 'lenkų',
        ];
        foreach ($golden['expected']['books'] as $i => $book) {
            self::assertNull($book['language']);
            $golden['expected']['books'][$i]['language'] = $languages[basename(Typed::string($book['source_url']))];
        }

        return $golden;
    }
}
