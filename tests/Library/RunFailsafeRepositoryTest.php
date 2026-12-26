<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Enums\RunActor;
use App\Enums\RunEvent;
use App\Models\Shop;
use App\Repositories\RunFailsafeRepository;
use App\Runs\RunFailsafe;
use App\Schema\Migrator;
use App\Support\Database;
use Illuminate\Support\Facades\DB;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

/**
 * finalize() writes on a connection of its own, so a transaction cannot undo it: it gets a scratch database.
 */
final class RunFailsafeRepositoryTest extends TestCase
{
    private const string INSERT_RUN = 'insert into scrape_runs (shop_id, phase, status, started_at, urls_processed)
        values (?, \'scan\', ?, now(), 0) returning id';

    private static string $scratch = '';

    public static function setUpBeforeClass(): void
    {
        self::$scratch = 'bs_failsafe_test_' . getmypid();
        $admin = Migrator::connect(self::dsn('postgres'));
        $admin->exec('drop database if exists "' . self::$scratch . '" with (force)');
        $admin->exec('create database "' . self::$scratch . '"');
        new Migrator(self::scratch(), Migrator::defaultDir())->apply();
    }

    public static function tearDownAfterClass(): void
    {
        Migrator::connect(self::dsn('postgres'))
            ->exec('drop database if exists "' . self::$scratch . '" with (force)');
    }

    #[DataProvider('verdicts')]
    public function testFinalizeRecordsTheVerdictAndItsEvent(string $status, string $event): void
    {
        $runId = $this->scratchRun('running');

        self::assertTrue(new RunFailsafeRepository()->finalize(
            $runId,
            $status,
            'because',
            true,
            self::dsn(self::$scratch),
        ));

        self::assertSame([
            'status' => $status,
            'close_reason' => 'because',
            'resumable_after_failure' => true,
            'finished' => true,
        ], $this->storedRun($runId));
        self::assertSame([[
            'event_type' => $event,
            'actor' => 'system',
            'reason' => 'because',
        ]], $this->events($runId));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function verdicts(): iterable
    {
        yield 'failed' => ['failed', 'failed'];
        yield 'completed' => ['completed', 'completed'];
    }

    public function testARunIsNotResumableUnlessTheCallerSaysSo(): void
    {
        $viaRepository = $this->scratchRun('running');
        $viaFailsafe = $this->scratchRun('running');

        new RunFailsafeRepository()->finalize($viaRepository, 'failed', 'x', dsn: self::dsn(self::$scratch));
        new RunFailsafe()->finalize($viaFailsafe, 'failed', 'x', dsn: self::dsn(self::$scratch));

        self::assertFalse($this->storedRun($viaRepository)['resumable_after_failure']);
        self::assertFalse($this->storedRun($viaFailsafe)['resumable_after_failure']);
    }

    public function testAFinishedRunKeepsItsVerdict(): void
    {
        $runId = $this->scratchRun('completed');

        self::assertFalse(new RunFailsafeRepository()->finalize($runId, 'failed', 'late', dsn: self::dsn(self::$scratch)));
        self::assertSame('completed', $this->storedRun($runId)['status']);
        self::assertSame([], $this->events($runId));
    }

    public function testFinalizeBoundsItsStatementsSoALockedRunCannotHangTheProcess(): void
    {
        $runId = $this->scratchRun('running');
        $pdo = self::scratch();
        $pdo->exec('create table statement_limits (value text)');
        $pdo->exec("create function note_limit() returns trigger language plpgsql as \$\$
            begin
                insert into statement_limits values (current_setting('statement_timeout'));
                return new;
            end \$\$");
        $pdo->exec('create trigger note_limit before update on scrape_runs for each row execute function note_limit()');

        try {
            new RunFailsafeRepository()->finalize($runId, 'failed', 'x', dsn: self::dsn(self::$scratch));
            $limits = $pdo->prepare('select value from statement_limits');
            $limits->execute();
            self::assertSame(['5s'], $limits->fetchAll(PDO::FETCH_COLUMN));
        } finally {
            $pdo->exec('drop function note_limit() cascade');
            $pdo->exec('drop table statement_limits');
        }
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    #[DataProvider('payloads')]
    public function testRecordEventStoresTheEvent(?array $payload, ?string $stored): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();

        try {
            $shopId = Shop::firstOrCreate([
                'name' => 'failsafe-test',
            ], [
                'base_url' => 'https://failsafe.test',
            ])->id;
            $runId = DB::scalar(self::INSERT_RUN, [$shopId, 'running']);
            self::assertIsInt($runId);

            new RunFailsafeRepository()->recordEvent($runId, RunEvent::Paused, $payload, RunActor::Operator);

            self::assertEquals([(object) [
                'event_type' => 'paused',
                'actor' => 'operator',
                'payload' => $stored,
            ]], DB::table('scrape_run_events')
                ->where('run_id', $runId)
                ->get(['event_type', 'actor', 'payload'])
                ->all());
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null, string|null}>
     */
    public static function payloads(): iterable
    {
        yield 'with details' => [[
            'attempt' => 2,
        ], '{"attempt": 2}'];
        yield 'without details' => [null, null];
    }

    private function scratchRun(string $status): int
    {
        $pdo = self::scratch();
        $shop = $pdo->prepare(
            "insert into shops (name, base_url) values ('failsafe-test', 'https://failsafe.test')
             on conflict (name) do update set base_url = excluded.base_url returning id",
        );
        $shop->execute();

        $run = $pdo->prepare(self::INSERT_RUN);
        $run->execute([$shop->fetchColumn(), $status]);

        $id = $run->fetchColumn();
        self::assertIsInt($id);

        return $id;
    }

    /**
     * @return array<mixed>
     */
    private function storedRun(int $runId): array
    {
        $statement = self::scratch()->prepare(
            'select status, close_reason, resumable_after_failure, finished_at is not null as finished
               from scrape_runs where id = ?',
        );
        $statement->execute([$runId]);

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return array<mixed>
     */
    private function events(int $runId): array
    {
        $statement = self::scratch()->prepare(
            "select event_type, actor, payload ->> 'reason' as reason from scrape_run_events where run_id = ?",
        );
        $statement->execute([$runId]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function scratch(): PDO
    {
        return Migrator::connect(self::dsn(self::$scratch));
    }

    private static function dsn(string $database): string
    {
        $base = TestDatabase::dsn();

        return substr($base, 0, (int) strrpos($base, '/')) . '/' . $database;
    }
}
