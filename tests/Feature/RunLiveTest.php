<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FixtureDatabase;
use Tests\Support\TestDatabase;
use Tests\Support\Typed;
use Tests\TestCase;
use Tests\UsesTestDatabase;

#[Group('db')]
final class RunLiveTest extends TestCase
{
    use UsesTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'dashboard.authentication_disabled' => true,
        ]);
        $this->useTestDatabase(FixtureDatabase::ensure(TestDatabase::dsn()));
        DB::beginTransaction();
        $this->travelTo('2026-01-01 12:00:00+00');
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    #[DataProvider('healths')]
    public function testHealthTellsAHungRequestFromADeadProcess(
        string $status,
        ?int $heartbeatAge,
        int $requestAge,
        string $expected,
    ): void {
        $runId = $this->createRun($status, $heartbeatAge);
        $this->item($runId, 'processing', [
            'claimed_at' => now()->subSeconds($requestAge),
        ]);

        $this->getJson("/api/runs/{$runId}/live")->assertOk()->assertJsonPath('health', $expected);
    }

    /**
     * @return iterable<string, array{string, ?int, int, string}>
     */
    public static function healths(): iterable
    {
        yield 'healthy' => ['running', 30, 30, 'healthy'];
        yield 'a request is hung' => ['running', 5, 31, 'stuck'];
        yield 'the heartbeat stopped' => ['running', 31, 31, 'dead'];
        yield 'no heartbeat since an old start' => ['running', null, 5, 'dead'];
        yield 'paused' => ['paused', 500, 500, ''];
        yield 'finished' => ['completed', 500, 500, ''];
    }

    public function testTheEtaFollowsTheRateOfTheLastMinute(): void
    {
        $runId = $this->createRun('running', 1);
        foreach ([10, 50, 61] as $age) {
            $this->item($runId, 'done', [
                'done_at' => now()->subSeconds($age),
            ]);
        }
        for ($i = 0; $i < 6; $i++) {
            $this->item($runId, 'pending');
        }

        $this->getJson("/api/runs/{$runId}/live")->assertOk()
            ->assertJsonPath('rate.done', 2)
            ->assertJsonPath('eta_min', 3);
    }

    private function createRun(string $status, ?int $heartbeatAge): int
    {
        return DB::table('scrape_runs')->insertGetId([
            'shop_id' => $this->shopId(),
            'phase' => 'scan',
            'status' => $status,
            'urls_processed' => 0,
            'started_at' => now()->subHour(),
            'last_heartbeat' => $heartbeatAge === null ? null : now()->subSeconds($heartbeatAge),
        ]);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function item(int $runId, string $status, array $values = []): void
    {
        DB::table('scrape_url_items')->insert([
            'run_id' => $runId,
            'shop_id' => $this->shopId(),
            'url' => 'https://run-live.test/' . uniqid(),
            'status' => $status,
            'created_at' => now(),
            ...$values,
        ]);
    }

    private function shopId(): int
    {
        return Typed::int(DB::table('shops')->where('name', 'synthetic')->value('id'));
    }
}
