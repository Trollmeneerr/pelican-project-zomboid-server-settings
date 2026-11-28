<?php

namespace ZomboidConfigManager\Providers;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider;
use Illuminate\Support\Facades\Route;
use ZomboidConfigManager\Http\Controllers\LiveMapProxyController;

class ZomboidConfigRouteServiceProvider extends RouteServiceProvider
{
    public function boot(): void
    {
        $this->routes(function () {
            // Authenticated HTML entry point for the embedded map iframe
            Route::middleware(['web', 'auth'])
                ->prefix('zomboid-config')
                ->group(function () {
                    Route::get('/live-map-frame', [LiveMapProxyController::class, 'show'])
                        ->name('zomboid-config-manager.live-map-frame-default');

                    Route::get('/live-map-frame/{provider}', [LiveMapProxyController::class, 'showProvider'])
                        ->where('provider', '[A-Za-z0-9_-]+')
                        ->name('zomboid-config-manager.live-map-frame');
                });

            // Static pure-JS location picker script
            Route::get('/zomboid-config/picker.js', [LiveMapProxyController::class, 'pickerScript'])
                ->name('zomboid-config.picker-js');

            // Stateless, extensionless tile & asset proxy routes (no session locking, no auth redirects on anonymous tiles)
            Route::prefix('zomboid-config')
                ->group(function () {
                    Route::match(['get', 'head'], '/tile', [LiveMapProxyController::class, 'tileProxy'])
                        ->name('zomboid-config-manager.tile-proxy');

                    Route::match(['get', 'head'], '/live-map-asset/{provider}/{path}', [LiveMapProxyController::class, 'assetProxy'])
                        ->where([
                            'provider' => '[A-Za-z0-9_-]+',
                            'path' => '.*',
                        ])
                        ->name('zomboid-config-manager.live-map-asset');
                });
        });
    }
}
