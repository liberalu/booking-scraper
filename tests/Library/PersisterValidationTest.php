<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Crawler\IssueBuffer;
use App\Crawler\Persister;
use App\Models\Shop;
use App\Support\Database;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class PersisterValidationTest extends TestCase
{
    private int $shopId;

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();
        $this->shopId = Shop::firstOrCreate([
            'name' => 'persister-validation',
        ], [
            'base_url' => 'https://persister-validation.test',
        ])->id;
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    #[DataProvider('unusableTitles')]
    public function testAPageWithoutAUsableTitleIsRejected(mixed $title): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Parsed page for https://persister-validation.test/a has no title');

        new Persister()->persist($this->shopId, 'https://persister-validation.test/a', [
            'title' => $title,
            'price' => '5.00',
        ]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unusableTitles(): iterable
    {
        yield 'blank' => ['   '];
        yield 'not text' => [123];
    }

    public function testTheTitleIsStoredTrimmed(): void
    {
        ['result' => $result] = new Persister()->persist($this->shopId, 'https://persister-validation.test/a', [
            'title' => "  Altorių šešėly \n",
            'price' => '5.00',
        ]);

        self::assertSame('Altorių šešėly', $result->shopBook->refresh()->title);
    }

    public function testOnlyAValueThatDisappearedIsReportedAsCleared(): void
    {
        $issues = new IssueBuffer();
        $persister = new Persister(issues: $issues);
        $url = 'https://persister-validation.test/a';
        $page = [
            'title' => 'Altorių šešėly',
            'price' => '5.00',
            'isbn' => '9780306406157',
        ];
        ['result' => $result] = $persister->persist($this->shopId, $url, $page);
        $bookId = DB::table('books')->insertGetId([
            'title' => 'Altorių šešėly',
            'data_source' => 'manual',
        ], 'id');
        DB::table('shop_books')->where('id', $result->shopBook->id)->update([
            'book_id' => $bookId,
            'match_status' => 'matched',
        ]);

        $persister->persist($this->shopId, $url, [
            ...$page,
            'isbn' => '9780804429573',
            'publisher' => 'Vaga',
        ]);

        self::assertSame([[
            'url' => $url,
            'field' => 'book_id',
            'issue' => 'field_cleared',
            'raw_value' => "was: {$bookId}",
        ]], $issues->drain());
    }
}
