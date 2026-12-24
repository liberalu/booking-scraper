<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Book;
use App\Repositories\BookDetailReadRepository;
use App\Repositories\CanonicalBookRepository;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FixtureDatabase;
use Tests\TestCase;
use Tests\UsesTestDatabase;

final class BookDetailLibraryFieldsTest extends TestCase
{
    use UsesTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useTestDatabase(FixtureDatabase::ensure(
            getenv('TEST_DATABASE_URL')
                ?: 'postgresql://postgres:postgres@localhost:5433/book_scraper_php_test',
        ));
    }

    #[Group('db')]
    public function test_the_book_page_gets_the_work_the_edition_and_every_language(): void
    {
        DB::beginTransaction();
        try {
            $id = (new CanonicalBookRepository)->upsert([
                'title' => 'Eragonas', 'libis_code' => 'TEST-DETAIL-1', 'languages' => ['prancūzų', 'anglų'],
                'edition' => '8-asis leid.', 'work_code' => 'LNB:DD+q;=BZ', 'work_title' => 'Eragon (Eragonas)',
            ]);

            $detail = (new BookDetailReadRepository)->show(Book::query()->findOrFail($id));

            $this->assertSame(['prancūzų', 'anglų'], $detail['languages']);
            $this->assertSame('8-asis leid.', $detail['edition']);
            $this->assertSame('LNB:DD+q;=BZ', $detail['work_code']);
            $this->assertSame('Eragon (Eragonas)', $detail['work_title']);
        } finally {
            DB::rollBack();
        }
    }
}
