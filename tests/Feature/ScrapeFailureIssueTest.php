<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FixtureDatabase;
use Tests\Support\TestDatabase;
use Tests\TestCase;
use Tests\UsesTestDatabase;

/**
 * The issue list mixes two tables that number their rows separately. A failure opened by its bare id
 * answered 404, or showed the validation issue with the same number.
 */
final class ScrapeFailureIssueTest extends TestCase
{
    use UsesTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'dashboard.authentication_disabled' => true,
        ]);
        $this->useTestDatabase(FixtureDatabase::ensure(TestDatabase::dsn(), recreate: true));
    }

    #[Group('db')]
    public function testAListedFailureOpensAndChangesState(): void
    {
        $listed = $this->getJson('/api/issues?kind=scrape_failure&state=all&per_page=1')->assertOk();
        $id = $listed->json('issues.0.id');
        self::assertIsInt($id);

        $this->getJson("/api/issues/F-{$id}")->assertOk()
            ->assertJsonPath('id', $id)
            ->assertJsonPath('kind', 'scrape_failure')
            ->assertJsonPath('url', $listed->json('issues.0.url'));

        $validation = DB::table('validation_issues')->orderBy('id')->pluck('lifecycle_state', 'id')->all();
        $this->patchJson("/api/issues/F-{$id}/lifecycle?state=acknowledged")->assertOk()
            ->assertExactJson([
                'id' => $id,
                'lifecycle_state' => 'acknowledged',
            ]);

        self::assertSame('acknowledged', DB::table('scrape_failures')->where('id', $id)->value('lifecycle_state'));
        self::assertNotNull(DB::table('scrape_failures')->where('id', $id)->value('acknowledged_at'));
        self::assertSame($validation, DB::table('validation_issues')->orderBy('id')->pluck('lifecycle_state', 'id')->all());
    }

    #[Group('db')]
    public function testAnUnknownFailureOrStateIsRefused(): void
    {
        $this->getJson('/api/issues/F-999999999')->assertNotFound();
        $this->patchJson('/api/issues/F-999999999/lifecycle?state=resolved')->assertNotFound();
        $this->patchJson('/api/issues/F-1/lifecycle?state=nonsense')->assertClientError();
    }
}
