<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Models\Book;
use App\Models\CronJob;
use App\Models\DiscoveredUrl;
use App\Models\Price;
use App\Models\ScrapeRun;
use App\Models\Shop;
use App\Models\ShopAuthor;
use App\Models\ShopBook;
use App\Support\Database;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class ModelAttributesTest extends TestCase
{
    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        Date::setTestNow();
        DB::rollBack();
    }

    /**
     * @param class-string<Model> $class
     */
    #[DataProvider('castAttributes')]
    public function testAttributesAreReadInTheirDeclaredType(string $class, string $attribute, mixed $raw, mixed $expected): void
    {
        $model = new $class();
        $model->setAttribute($attribute, $raw);

        self::assertSame($expected, $model->getAttribute($attribute));
    }

    /**
     * @return iterable<string, array{class-string<Model>, string, mixed, mixed}>
     */
    public static function castAttributes(): iterable
    {
        yield 'cron job enabled' => [CronJob::class, 'enabled', 1, true];
        yield 'url fail count' => [DiscoveredUrl::class, 'fail_count', '3', 3];
        yield 'price in stock' => [Price::class, 'in_stock', 0, false];
        yield 'book languages' => [Book::class, 'languages', 'lietuvių', ['lietuvių']];
        yield 'run urls total' => [ScrapeRun::class, 'urls_total', '12', 12];
    }

    public function testAuthorCreationTimeIsADate(): void
    {
        $author = new ShopAuthor([
            'created_at' => '2026-03-04 05:06:07',
        ]);

        $createdAt = $author->getAttribute('created_at');
        self::assertInstanceOf(DateTimeInterface::class, $createdAt);
        self::assertSame('2026-03-04 05:06:07', $createdAt->format('Y-m-d H:i:s'));
    }

    public function testAMissingTimestampIsFilledInOnCreateAndAGivenOneIsKept(): void
    {
        Date::setTestNow('2026-03-04 05:06:07');
        $book = ShopBook::create([
            'shop_id' => Shop::firstOrCreate([
                'name' => 'defaults-test',
            ], [
                'base_url' => 'https://defaults-test.test',
            ])->id,
            'url' => 'https://defaults-test.test/a',
            'title' => 'A',
            'first_seen_at' => '2020-01-02 03:04:05',
        ])->refresh();

        self::assertSame('2020-01-02 03:04:05', $book->first_seen_at->utc()->format('Y-m-d H:i:s'));
        self::assertSame('2026-03-04 05:06:07', $book->last_seen_at->utc()->format('Y-m-d H:i:s'));
    }
}
