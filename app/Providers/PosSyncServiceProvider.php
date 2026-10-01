<?php

namespace App\Providers;

use App\Console\Commands\PosSyncReset;
use App\Console\Commands\PosSyncSnapshot;
use App\Console\Commands\PosTerminalIssue;
use App\Console\Commands\PosTerminalRevoke;
use App\Http\Middleware\AuthenticatePosTerminal;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Self-contained wiring for the read-only POS sync API. Registered from
 * bootstrap/providers.php; touches no other existing file.
 */
class PosSyncServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('pos.terminal', AuthenticatePosTerminal::class);

        RateLimiter::for('pos-sync', fn (Request $request) => Limit::perMinute(config('pos-sync.rate_limit_per_minute'))
            ->by('pos-terminal:'.$request->attributes->get('pos_terminal')?->id));

        RateLimiter::for('pos-sync-snapshot', fn (Request $request) => Limit::perHour(config('pos-sync.snapshot_rate_limit_per_hour'))
            ->by('pos-terminal-snapshot:'.$request->attributes->get('pos_terminal')?->id));

        if (! $this->app->routesAreCached()) {
            Route::prefix('api/pos/sync')
                ->middleware('pos.terminal')
                ->group(base_path('routes/pos-sync.php'));
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                PosTerminalIssue::class,
                PosTerminalRevoke::class,
                PosSyncSnapshot::class,
                PosSyncReset::class,
            ]);

            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->command('pos-sync:snapshot')->everyFiveMinutes()->withoutOverlapping();
            });
        }
    }
}
