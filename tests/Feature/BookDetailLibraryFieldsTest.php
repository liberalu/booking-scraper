<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Book;
use App\Services\Books\BookDetailService;
use App\Services\Books\CanonicalBookUpsertService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FixtureDatabase;
use Tests\Support\TestDatabase;
use Tests\TestCase;
use Tests\UsesTestDatabase;

final class BookDetailLibraryFieldsTest extends TestCase
{
    use UsesTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useTestDatabase(FixtureDatabase::ensure(
            TestDatabase::dsn(),
        ));
    }

    #[Group('db')]
    public function testTheBookPageGetsTheWorkTheEditionAndEveryLanguage(): void
    {
        DB::beginTransaction();

        try {
            $id = new CanonicalBookUpsertService()->upsert([
                'title' => 'Eragonas',
                'libis_code' => 'TEST-DETAIL-1',
                'languages' => ['prancūzų', 'anglų'],
                'edition' => '8-asis leid.',
                'work_code' => 'LNB:DD+q;=BZ',
                'work_title' => 'Eragon (Eragonas)',
                'original_title' => 'Eragon',
                'binding' => 'hardcover',
            ]);

            $detail = resolve(BookDetailService::class)->show(Book::query()->findOrFail($id))->toArray();

            self::assertSame(['prancūzų', 'anglų'], $detail['languages']);
            self::assertSame('8-asis leid.', $detail['edition']);
            self::assertSame('LNB:DD+q;=BZ', $detail['work_code']);
            self::assertSame('Eragon (Eragonas)', $detail['work_title']);
            self::assertSame('Eragon', $detail['original_title']);
            self::assertSame('hardcover', $detail['binding']);
        } finally {
            DB::rollBack();
        }
    }
}
