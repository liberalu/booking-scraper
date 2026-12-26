<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\RunLauncher;
use App\Support\CrawlSpawner;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(RunLauncher::class, CrawlSpawner::class);
    }

    public function boot(): void
    {
        Model::shouldBeStrict(config('app.env') !== 'production');
        RateLimiter::for('spawn', static fn (Request $request): Limit => Limit::perMinute(30)->by($request->ip() ?? 'unknown'));
    }
}
