<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Models\ScrapeRun;
use App\Support\Database;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestDatabase;

/**
 * Every test needs a process nobody has booted yet, and must not leave its bindings to the suite.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DatabaseTest extends TestCase
{
    public function testBootServesTheFacadeTheCapsuleAndEloquentWithoutLaravel(): void
    {
        $capsule = Database::boot(TestDatabase::dsn());
        $expected = Database::connectionConfig(TestDatabase::dsn())['database'];

        self::assertSame($expected, DB::scalar('select current_database()'));
        self::assertSame($expected, Capsule::connection()->scalar('select current_database()'));
        self::assertSame($capsule->getDatabaseManager(), Model::getConnectionResolver());
        self::assertSame(dirname(__DIR__, 2), base_path());
    }

    public function testBootLeavesAnApplicationThatAlreadyServesTheDatabaseInPlace(): void
    {
        $laravel = new Application();
        $laravel->instance('db', 'the database of the application');
        Facade::setFacadeApplication($laravel);

        $capsule = Database::boot(TestDatabase::dsn());

        self::assertSame($laravel, Facade::getFacadeApplication());
        self::assertSame($capsule->getConnection(), Capsule::connection());
        self::assertSame($capsule->getDatabaseManager(), Model::getConnectionResolver());
    }

    public function testBootingAgainTakesBackTheBindingsATornDownApplicationLeft(): void
    {
        $capsule = Database::boot(TestDatabase::dsn());

        $other = new Capsule();
        $other->setAsGlobal();
        $other->bootEloquent();

        $tornDown = new Application();
        $tornDown->instance('db', $other->getDatabaseManager());
        Facade::setFacadeApplication($tornDown);
        Facade::clearResolvedInstances();
        self::assertSame($other->getDatabaseManager(), DB::getFacadeRoot());
        $tornDown->flush();

        self::assertSame($capsule, Database::boot());
        self::assertSame($capsule->getDatabaseManager(), DB::getFacadeRoot());
        self::assertSame($capsule->getConnection(), Capsule::connection());
        self::assertSame($capsule->getDatabaseManager(), Model::getConnectionResolver());
    }

    public function testModelsKeepTheirListenersWhenBootReplacesTheDispatcher(): void
    {
        $this->bootModelOnAnotherDispatcher();
        Database::boot(TestDatabase::dsn());
        self::assertTrue($this->fillsDefaults());

        $this->bootModelOnAnotherDispatcher();
        Facade::setFacadeApplication(new Application());
        Database::boot();
        self::assertTrue($this->fillsDefaults());
    }

    public function testReadingTheManagerDoesNotRebindTheFacades(): void
    {
        $capsule = Database::boot(TestDatabase::dsn());
        $other = new Application();
        Facade::setFacadeApplication($other);

        self::assertSame($capsule->getDatabaseManager(), Database::manager());
        self::assertSame($other, Facade::getFacadeApplication());
    }

    public function testTheBootedDatabaseWinsOverTheEnvironment(): void
    {
        putenv('DATABASE_URL=postgresql://env.test/from_environment');
        Database::boot('postgresql://booted.test/from_boot');

        self::assertSame('from_boot', Database::connectionConfig()['database']);
        self::assertSame('explicit', Database::connectionConfig('postgresql://x.test/explicit')['database']);
    }

    /**
     * @param array{string, int, string, string, string} $expected
     */
    #[DataProvider('dsns')]
    public function testReadsADsn(string $dsn, array $expected): void
    {
        $config = Database::connectionConfig($dsn);

        self::assertSame($expected, [
            $config['host'],
            $config['port'],
            $config['database'],
            $config['username'],
            $config['password'],
        ]);
    }

    /**
     * @return iterable<string, array{string, array{string, int, string, string, string}}>
     */
    public static function dsns(): iterable
    {
        yield 'everything given' => [
            'postgresql://reader:secret@db.test:6543/books',
            ['db.test', 6543, 'books', 'reader', 'secret'],
        ];
        yield 'driver suffix in the scheme' => [
            'postgresql+psycopg2://reader:secret@db.test:6543/books',
            ['db.test', 6543, 'books', 'reader', 'secret'],
        ];
        yield 'escaped credentials' => [
            'postgresql://re%40der:s%2Fcret@db.test/books',
            ['db.test', 5432, 'books', 're@der', 's/cret'],
        ];
        yield 'host only' => [
            'postgresql://db.test',
            ['db.test', 5432, '', 'postgres', ''],
        ];
    }

    #[DataProvider('unusableDsns')]
    public function testRejectsADsnWithoutAHost(string $dsn): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains("Unparseable database URL: {$dsn}");
        Database::connectionConfig($dsn);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableDsns(): iterable
    {
        yield 'malformed' => ['postgresql:///books'];
        yield 'a bare name' => ['books'];
    }

    private function bootModelOnAnotherDispatcher(): void
    {
        Model::clearBootedModels();
        Model::setEventDispatcher(new Dispatcher());
        new ScrapeRun();
    }

    private function fillsDefaults(): bool
    {
        new ScrapeRun();

        return Model::getEventDispatcher()?->hasListeners('eloquent.creating: ' . ScrapeRun::class) === true;
    }
}
