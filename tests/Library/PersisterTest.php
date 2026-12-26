<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Crawler\ItemBuilder;
use App\Crawler\Persister;
use App\Models\DiscoveredUrl;
use App\Models\Price;
use App\Models\Shop;
use App\Models\ShopBookAttribute;
use App\Parsers\Vaga\Parser;
use App\Repositories\CrawlerPersistenceRepository;
use App\Support\Database;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestDatabase;
use Tests\Support\Typed;

#[Group('db')]
final class PersisterTest extends TestCase
{
    private static ?Capsule $capsule = null;
    private Persister $persister;
    private int $shopId;

    protected function setUp(): void
    {
        self::$capsule ??= Database::boot(
            TestDatabase::dsn(),
        );
        DB::beginTransaction();

        $this->persister = new Persister();

        $this->shopId = Shop::firstOrCreate(
            [
                'name' => 'persister-test',
            ],
            [
                'base_url' => 'https://persister.test',
            ],
        )->id;
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    public function testPersistsTheFixtureProductEndToEnd(): void
    {
        $url = 'https://persister.test/sirdies-kauleliai';
        ['result' => $result] = $this->persister->persist($this->shopId, $url, $this->fixture());

        $book = $result->shopBook;
        self::assertTrue($result->created);
        self::assertSame('Širdies kauleliai', $book->title);
        self::assertSame('Colleen Hoover', $book->author);
        self::assertSame('9786090901595', $book->isbn);
        self::assertSame('1005584', $book->sku);
        self::assertSame('Baltos lankos', $book->publisher);
        self::assertSame(2025, $book->year);
        self::assertSame('paperback', $book->format);
        self::assertSame('book', $book->type);
        self::assertTrue($book->in_stock);
        self::assertSame('16.32', (string) $book->price);
        self::assertSame('24.39', (string) $book->price_original);
        self::assertSame(
            ['Meilės romanai', 'Jausmų romanai', 'Širdies kauleliai'],
            $book->categories,
        );
    }

    public function testWritesThePagePropertiesAsAttributes(): void
    {
        ['result' => $result] = $this->persister->persist(
            $this->shopId,
            'https://persister.test/sirdies-kauleliai',
            $this->fixture(),
        );

        $attrs = ShopBookAttribute::where('shop_book_id', $result->shopBook->id)
            ->pluck('value', 'key')
            ->all();

        self::assertSame('336', $attrs['pages']);
        self::assertSame('Minkštas', $attrs['cover_type']);
    }

    public function testAppendsAPriceRowOnEveryScrape(): void
    {
        $url = 'https://persister.test/sirdies-kauleliai';
        $parsed = $this->fixture();

        ['result' => $first] = $this->persister->persist($this->shopId, $url, $parsed);
        $this->persister->persist($this->shopId, $url, $parsed);
        $this->persister->persist($this->shopId, $url, $parsed);

        self::assertSame(
            3,
            Price::where('shop_book_id', $first->shopBook->id)->count(),
        );
    }

    public function testNoPriceRowWhenThePageHasNoPrice(): void
    {
        $parsed = $this->fixture();
        $parsed['price'] = null;

        ['result' => $result, 'price_written' => $written] = $this->persister->persist(
            $this->shopId,
            'https://persister.test/no-price',
            $parsed,
        );

        self::assertFalse($written);
        self::assertSame(0, Price::where('shop_book_id', $result->shopBook->id)->count());
    }

    public function testLinksTheUrlRowAndMarksItProduct(): void
    {
        $url = 'https://persister.test/sirdies-kauleliai';
        ['result' => $result] = $this->persister->persist($this->shopId, $url, $this->fixture());

        $row = DiscoveredUrl::where('shop_id', $this->shopId)
            ->where('normalized_url', $url)
            ->firstOrFail();

        self::assertSame($result->shopBook->id, $row->shop_book_id);

        self::assertSame('product', $row->url_type);
    }

    public function testMissingIsbnMarksTheUrlPartialSoTheDeltaScanRetries(): void
    {
        $parsed = $this->fixture();
        $parsed['isbn'] = null;

        $this->persister->persist($this->shopId, 'https://persister.test/partial', $parsed);

        $row = DiscoveredUrl::where('shop_id', $this->shopId)
            ->where('normalized_url', 'https://persister.test/partial')
            ->firstOrFail();

        self::assertSame('product_partial', $row->url_type);
    }

    /**
     * @param array<string, mixed> $parsed
     */
    #[DataProvider('verdicts')]
    public function testOnlyABookPageOrAnIsbnUndoesANonProductVerdict(array $parsed, string $expected): void
    {
        $canonical = 'https://persister.test/knyga';
        $alias = 'https://persister.test/kategorija/knyga';
        foreach ([$canonical, $alias] as $url) {
            DiscoveredUrl::create([
                'shop_id' => $this->shopId,
                'url' => $url,
                'normalized_url' => $url,
                'source' => 'sitemap',
                'url_type' => 'non_product',
            ]);
        }

        $this->persister->persist($this->shopId, $alias, [
            'title' => 'Knyga',
            'price' => '5.00',
            ...$parsed,
        ], canonicalUrl: $canonical);

        self::assertSame(
            [$expected, $expected],
            DB::table('discovered_urls')->where('shop_id', $this->shopId)->pluck('url_type')->all(),
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function verdicts(): iterable
    {
        yield 'listing' => [[], 'non_product'];
        yield 'page judged not a book' => [[
            'is_book_product' => false,
        ], 'non_product'];
        yield 'book page without an isbn' => [[
            'is_book_product' => true,
        ], 'product_partial'];
        yield 'listing with an isbn' => [[
            'isbn' => '9786090901595',
        ], 'product'];
    }

    public function testACompleteRescrapePromotesPartialToProduct(): void
    {
        $url = 'https://persister.test/promote';
        $partial = $this->fixture();
        $partial['isbn'] = null;
        $this->persister->persist($this->shopId, $url, $partial);

        $this->persister->persist($this->shopId, $url, $this->fixture());

        self::assertSame(
            'product',
            DiscoveredUrl::where('shop_id', $this->shopId)
                ->where('normalized_url', $url)->firstOrFail()->url_type,
        );
    }

    public function testAPartialRescrapeDoesNotDemoteACompleteRow(): void
    {
        $url = 'https://persister.test/sticky';
        $this->persister->persist($this->shopId, $url, $this->fixture());

        $partial = $this->fixture();
        $partial['isbn'] = null;
        $this->persister->persist($this->shopId, $url, $partial);

        self::assertSame(
            'product',
            DiscoveredUrl::where('shop_id', $this->shopId)
                ->where('normalized_url', $url)->firstOrFail()->url_type,
        );
    }

    public function testRecordsFieldChanges(): void
    {
        $url = 'https://persister.test/changes';
        $this->persister->persist($this->shopId, $url, $this->fixture());

        $changed = $this->fixture();
        $changed['title'] = 'Renamed Title';
        $changed['price'] = '19.99';
        ['result' => $result] = $this->persister->persist($this->shopId, $url, $changed);

        $rows = DB::table('shop_book_changes')
            ->where('shop_book_id', $result->shopBook->id)
            ->pluck('new_value', 'field')
            ->all();

        self::assertSame('Renamed Title', $rows['title']);
    }

    public function testItemBuilderKeepsParserSuppliedProperties(): void
    {

        $built = ItemBuilder::fromParsed([
            'title' => 'X',
            'properties' => [
                'language' => 'lietuvių',
                'ean' => '123',
            ],
            'pages' => 100,
        ]);

        self::assertSame(
            [
                'language' => 'lietuvių',
                'ean' => '123',
                'pages' => 100,
            ],
            $built['properties'],
        );
    }

    public function testRepositoryTransactionRollsBackEveryWriteOnFailure(): void
    {
        $name = 'rollback-' . bin2hex(random_bytes(6));
        $repository = new CrawlerPersistenceRepository();

        try {
            $repository->transaction(function () use ($name): array {
                $shop = Shop::create([
                    'name' => $name,
                    'base_url' => "https://{$name}.test",
                ]);
                if ($shop->exists) {
                    throw new RuntimeException('force rollback');
                }

                return [];
            });
            self::fail('transaction failure was swallowed');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('force rollback', $runtimeException->getMessage());
        }

        self::assertFalse(Shop::where('name', $name)->exists());
    }

    public function testAPageDeclaringACanonicalUrlIsKeyedByIt(): void
    {
        $alias = 'https://persister.test/grozine-literatura/sirdies-kauleliai';
        $canonical = 'https://persister.test/sirdies-kauleliai';

        ['result' => $result] = $this->persister->persist($this->shopId, $alias, $this->fixture(), null, $canonical);

        self::assertSame($canonical, $result->shopBook->url);
        $linked = DiscoveredUrl::where('shop_id', $this->shopId)->where('shop_book_id', $result->shopBook->id)->pluck('url')->sort()->values()->all();
        self::assertSame([$alias, $canonical], $linked);
    }

    public function testABookRowKeyedByTheAliasIsDelisted(): void
    {
        $alias = 'https://persister.test/index.php?route=product/product&product_id=7';
        $canonical = 'https://persister.test/sirdies-kauleliai';
        $parsed = $this->fixture();
        $parsed['sku'] = null;
        ['result' => $stale] = $this->persister->persist($this->shopId, $alias, $parsed);
        self::assertTrue($stale->shopBook->is_active);

        ['result' => $result] = $this->persister->persist($this->shopId, $alias, $parsed, null, $canonical);

        self::assertNotSame($stale->shopBook->id, $result->shopBook->id);
        self::assertSame($canonical, $result->shopBook->url);
        self::assertFalse((bool) DB::table('shop_books')->where('id', $stale->shopBook->id)->value('is_active'));
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(): array
    {
        return Typed::map(Parser::parseProductPage(
            Typed::file(__DIR__ . '/../fixtures/vaga_product_page.html'),
        )->fields);
    }
}
