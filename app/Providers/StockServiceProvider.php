<?php

namespace App\Providers;

use App\Http\Middleware\AllowStockSync;
use App\Http\Middleware\AuthenticatePosTerminal;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Wiring for stock sync, kept apart from the registers' read-only sync API. */
class StockServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RateLimiter::for('stock-sync', fn (Request $request) => Limit::perMinute(60)
            ->by('stock-sync:'.$request->attributes->get('pos_terminal')?->id));

        if (! $this->app->routesAreCached()) {
            Route::prefix('api/pos/sync/stock')
                ->middleware([AuthenticatePosTerminal::class, AllowStockSync::class, 'throttle:stock-sync'])
                ->group(base_path('routes/stock-sync.php'));
        }
    }
}
