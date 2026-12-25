<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Books\CanonicalBookUpsertService;
use App\Services\Books\ShopBookUpsertService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FixtureDatabase;
use Tests\Support\TestDatabase;
use Tests\Support\Typed;
use Tests\TestCase;
use Tests\UsesTestDatabase;

/**
 * The two write actions of the book page: "Edit book" and "Add shop listing".
 */
#[Group('db')]
final class BookEditingTest extends TestCase
{
    use UsesTestDatabase;

    private const string URL = 'https://vaga.lt/test-book-editing';

    private int $bookId;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'dashboard.authentication_disabled' => true,
        ]);
        $this->useTestDatabase(FixtureDatabase::ensure(
            TestDatabase::dsn(),
        ));
        DB::beginTransaction();
        $this->bookId = $this->book('TEST-EDIT-1', '9786094799440');
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    public function testAnEditReplacesTheFieldsAndLeavesTheTranslator(): void
    {
        $this->putJson("/api/books/{$this->bookId}", $this->edit([
            'title' => 'Nauja',
            'isbns' => ['9786094799440', '978-609-00-0000-1'],
            'authors' => ['Kitas, Vardas', 'Murakami, Haruki'],
            'publisher' => 'Baltos lankos',
            'year' => '2021',
        ]))->assertOk();

        $book = $this->getJson("/api/books/{$this->bookId}")->assertOk();
        $book->assertJsonPath('title', 'Nauja')
            ->assertJsonPath('year', 2021)
            ->assertJsonPath('publisher', 'Baltos lankos')
            ->assertJsonPath('authors.*.name', ['Kitas, Vardas', 'Murakami, Haruki', 'Nauronaitė, Jūratė']);
        self::assertEqualsCanonicalizing(['9786094799440', '9786090000001'], $book->json('isbns.*.isbn'));
        self::assertSame(1, DB::table('authors')->where('normalized_name', 'like', 'murakami%haruki')->count());
    }

    public function testAnEditRefusesBadOrForeignIsbnsAndMissingFields(): void
    {
        $other = $this->book('TEST-EDIT-2', '9786090000001');
        $url = "/api/books/{$this->bookId}";

        $this->putJson($url, $this->edit([
            'isbns' => ['123'],
        ]))->assertUnprocessable();
        $this->putJson($url, $this->edit([
            'isbns' => ['9786090000001'],
        ]))
            ->assertConflict()->assertJsonPath('detail.existing_book_id', $other);
        $this->putJson($url, [
            'title' => 'Only a title',
        ])->assertUnprocessable();
        $this->getJson($url)->assertJsonPath('title', 'Giria');
    }

    public function testAListingWithoutAnIsbnCanBeLinkedByUrl(): void
    {
        $listing = $this->listing(null);
        $url = "/api/books/{$this->bookId}/listings";

        $this->postJson($url, [
            'url' => self::URL . '/?utm_source=x',
        ])->assertOk()
            ->assertJsonPath('shop_book_id', $listing)->assertJsonPath('changed', true);
        $this->postJson($url, [
            'url' => self::URL,
        ])->assertOk()->assertJsonPath('changed', false);
        $this->getJson("/api/books/{$this->bookId}")->assertJsonPath('shops.0.match_method', 'manual');

        $other = $this->book('TEST-EDIT-2', '9786090000001');
        $this->postJson("/api/books/{$other}/listings", [
            'url' => self::URL,
        ])
            ->assertConflict()->assertJsonPath('detail.existing_book_id', $this->bookId);
    }

    public function testAnUnknownUrlOrAnotherIsbnIsNotLinked(): void
    {
        $url = "/api/books/{$this->bookId}/listings";
        $this->postJson($url, [
            'url' => self::URL,
        ])->assertNotFound();

        $listing = $this->listing('9786090000001');
        $this->postJson($url, [
            'url' => self::URL,
        ])->assertUnprocessable();
        self::assertNull(DB::table('shop_books')->where('id', $listing)->value('book_id'));
    }

    private function book(string $code, string $isbn): int
    {
        return (new CanonicalBookUpsertService())->upsert([
            'title' => 'Giria',
            'libis_code' => $code,
            'isbns' => [$isbn],
            'authors' => [
                [
                    'name' => 'Murakami, Haruki',
                    'role' => 'author',
                ],
                [
                    'name' => 'Nauronaitė, Jūratė',
                    'role' => 'translator',
                ],
            ],
        ]);
    }

    private function listing(?string $isbn): int
    {
        $shopId = Typed::int(DB::table('shops')->orderBy('id')->value('id'));

        return (new ShopBookUpsertService())->upsert($shopId, self::URL, 'Giria', [
            'isbn' => $isbn,
        ])->shopBook->id;
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function edit(array $changes): array
    {
        return [...[
            'title' => 'Giria',
            'isbns' => [],
            'authors' => [],
            'publisher' => null,
            'year' => null,
        ], ...$changes];
    }
}
