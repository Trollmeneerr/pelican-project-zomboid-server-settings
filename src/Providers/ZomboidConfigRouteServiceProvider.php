<?php

namespace ZomboidConfigManager\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use ZomboidConfigManager\Http\Controllers\MapController;
use ZomboidConfigManager\Support\ServerFiles;

class ZomboidConfigRouteServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One Wings listing cache per request (or queued job).
        $this->app->scoped(ServerFiles::class);
    }

    public function boot(): void
    {
        Route::middleware(['web', 'auth'])
            ->prefix('zomboid-config')
            ->group(function () {
                Route::get('assets/{file}', [MapController::class, 'asset'])
                    ->where('file', '[a-z0-9.-]+')
                    ->name('zomboid-config-manager.asset');
                Route::get('map-info', [MapController::class, 'info'])
                    ->name('zomboid-config-manager.map-info');
            });
    }
}
