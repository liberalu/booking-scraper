<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Crawler\CrawlerContext;
use App\Crawler\Persister;
use App\Crawler\PersistItemProcessor;
use App\Repositories\CrawlerQueueRepository;
use App\Services\Books\CanonicalBookUpsertService;
use App\Support\Database;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;
use RoachPHP\ItemPipeline\Item;
use Tests\Support\TestDatabase;

/**
 * A library record becomes a canonical book, not a shop_book.
 */
final class CanonicalScanTest extends TestCase
{
    private const string URL = 'https://canonical.test/public/1';

    private int $shopId;
    private int $runId;

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();
        $this->shopId = DB::table('shops')->insertGetId(
            [
                'name' => 'canonical-test',
                'base_url' => 'https://canonical.test',
            ],
            'id',
        );
        $this->runId = DB::table('scrape_runs')->insertGetId([
            'shop_id' => $this->shopId,
            'phase' => 'scan',
            'status' => 'running',
            'started_at' => Date::now('UTC'),
            'urls_processed' => 0,
            'items_added' => 0,
            'items_updated' => 0,
            'errors_4xx' => 0,
            'errors_5xx' => 0,
            'error_count' => 0,
        ], 'id');
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    public function testASavedRecordLeavesTheDeltaQueue(): void
    {
        DB::table('discovered_urls')->insert([
            'shop_id' => $this->shopId,
            'url' => self::URL,
            'normalized_url' => self::URL,
            'source' => 'category',
            'url_type' => 'unknown',
            'fail_count' => 2,
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
        ]);
        $queue = new CrawlerQueueRepository();
        self::assertSame([self::URL], $queue->scanUrls($this->shopId, 'delta', 10));

        $this->persist();

        self::assertSame([], $queue->scanUrls($this->shopId, 'delta', 10));
        $row = DB::table('discovered_urls')->where('shop_id', $this->shopId)->sole();
        self::assertSame('product', $row->url_type);
        self::assertSame(0, $row->fail_count);
        self::assertSame(200, $row->last_http_status);
        self::assertNotNull($row->last_checked_at);
        self::assertSame($this->runId, $row->last_seen_run_id);
    }

    public function testTheWorkTheEditionAndEveryLanguageAreStored(): void
    {
        $id = new CanonicalBookUpsertService()->upsert([
            'title' => 'Eragonas',
            'libis_code' => 'TEST-WORK-1',
            'languages' => ['prancūzų', 'anglų'],
            'edition' => '8-asis leid.',
            'work_code' => 'LNB:DD+q;=BZ',
            'work_title' => 'Eragon (Eragonas)',
        ]);

        $book = DB::table('books')->where('id', $id)->sole();
        self::assertSame('{prancūzų,anglų}', $book->languages);
        self::assertSame('8-asis leid.', $book->edition);
        self::assertSame('LNB:DD+q;=BZ', $book->work_code);
        self::assertSame('Eragon (Eragonas)', $book->work_title);
    }

    public function testTheWholeLibraryRecordIsKeptAndRefreshed(): void
    {
        $record = [
            'title' => 'Jokių ribų',
            'libis_code' => 'TEST-UNIMARC-1',
            'original_title' => 'Zero limits',
            'binding' => 'hardcover',
        ];
        $service = new CanonicalBookUpsertService();
        $id = $service->upsert($record + [
            'unimarc' => '001 sena',
        ]);
        $service->upsert($record + [
            'unimarc' => '001 nauja',
        ]);
        $service->upsert($record);

        $book = DB::table('books')->where('id', $id)->sole();
        self::assertSame('Zero limits', $book->original_title);
        self::assertSame('hardcover', $book->binding);
        self::assertSame(['001 nauja'], DB::table('book_library_records')->where('book_id', $id)->pluck('unimarc')->all());
    }

    public function testARecordUpgradesTheBookInferredFromAShopWithTheSameIsbn(): void
    {
        $inferred = DB::table('books')->insertGetId([
            'data_source' => 'shop_inferred',
            'title' => 'Parduotuvės pavadinimas',
        ], 'id');
        DB::table('book_isbns')->insert([
            'book_id' => $inferred,
            'isbn' => '9789999999991',
            'isbn_type' => 'isbn13',
        ]);

        $this->persist();

        $book = DB::table('books')->where('libis_code', 'CANONICAL-TEST-1')->sole();
        self::assertSame($inferred, $book->id);
        self::assertSame('ibiblioteka', $book->data_source);
        self::assertSame('Bibliotekos pavadinimas', $book->title);
    }

    private function persist(): void
    {
        $context = new CrawlerContext();
        $context->bind(new Persister(), $this->shopId, $this->runId);
        new PersistItemProcessor($context)->processItem(new Item([
            'kind' => 'canonical',
            'url' => self::URL,
            'parsed' => [
                'data_source' => 'ibiblioteka',
                'libis_code' => 'CANONICAL-TEST-1',
                'title' => 'Bibliotekos pavadinimas',
                'isbns' => [[
                    'isbn' => '978-9999-99999-1',
                    'type' => 'isbn13',
                ]],
            ],
        ]));
        self::assertSame(1, $context->tally()['canonical']);
    }
}
