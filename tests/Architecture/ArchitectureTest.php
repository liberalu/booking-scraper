<?php

declare(strict_types=1);

namespace Tests\Architecture;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use PHPat\Selector\Selector;
use PHPat\Test\Attributes\TestRule;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

final class ArchitectureTest
{
    private const string APP = 'App';
    private const string CONTROLLERS = 'App\Http\Controllers';
    private const string DTO = 'App\DTO';
    private const string HTTP = 'App\Http';
    private const string MODELS = 'App\Models';
    private const string PROVIDERS = 'App\Providers';
    private const string REPOSITORIES = 'App\Repositories';
    private const string SERVICES = 'App\Services';
    private const string FRAMEWORK_HTTP = 'Illuminate\Http';

    #[TestRule]
    public function applicationClassesAreFinal(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::APP))
            ->excluding(Selector::isAbstract(), Selector::isInterface(), Selector::isEnum(), Selector::isTrait())
            ->should()
            ->beFinal()
            ->because('inheritance between application classes is not part of the design');
    }

    #[TestRule]
    public function modelsHoldPersistenceOnly(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::MODELS))
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace(self::HTTP),
                Selector::inNamespace(self::SERVICES),
                Selector::inNamespace(self::REPOSITORIES),
                Selector::inNamespace(self::PROVIDERS),
                Selector::inNamespace(self::FRAMEWORK_HTTP),
            )
            ->because('workflows belong in services and queries in repositories');
    }

    #[TestRule]
    public function httpLayerDoesNotBuildQueries(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::HTTP))
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::classname(DB::class),
                Selector::classname(EloquentBuilder::class),
                Selector::classname(QueryBuilder::class),
            )
            ->because('queries live in repositories');
    }

    #[TestRule]
    public function controllersTalkToServices(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::CONTROLLERS))
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::inNamespace(self::REPOSITORIES))
            ->because('a controller takes a request, calls one service and returns a response');
    }

    #[TestRule]
    public function servicesDoNotBuildQueries(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::SERVICES))
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::classname(DB::class),
                Selector::classname(EloquentBuilder::class),
                Selector::classname(QueryBuilder::class),
                Selector::inNamespace(self::HTTP),
                Selector::inNamespace(self::FRAMEWORK_HTTP),
            )
            ->because('services consume repositories and know nothing about the request');
    }

    #[TestRule]
    public function repositoriesKnowNothingAboutHttp(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::REPOSITORIES))
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace(self::HTTP),
                Selector::inNamespace(self::SERVICES),
                Selector::inNamespace(self::FRAMEWORK_HTTP),
            )
            ->because('a repository only reads and writes data');
    }

    #[TestRule]
    public function dataTransferObjectsAreImmutable(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::DTO))
            ->excluding(Selector::isEnum())
            ->should()
            ->beReadonly()
            ->because('a result that crosses layers must not change on the way');
    }

    #[TestRule]
    public function onlyInfrastructureUsesTheDatabaseFacade(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::APP))
            ->excluding(
                Selector::inNamespace(self::REPOSITORIES),
                Selector::inNamespace(self::PROVIDERS),
            )
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::classname(DB::class))
            ->because('transactions and raw queries start in a repository');
    }
}
