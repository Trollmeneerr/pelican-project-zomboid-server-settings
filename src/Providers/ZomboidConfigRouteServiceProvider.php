<?php

namespace ZomboidConfigManager\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use ZomboidConfigManager\Console\OfflineTickCommand;
use ZomboidConfigManager\Console\UpdatesTickCommand;
use ZomboidConfigManager\Http\Controllers\MapController;
use ZomboidConfigManager\Services\ZomboidOfflineSync;
use ZomboidConfigManager\Support\OfflineCopy;
use ZomboidConfigManager\Support\OfflineFiles;
use ZomboidConfigManager\Support\OfflineSync;
use ZomboidConfigManager\Support\ServerFiles;
use ZomboidConfigManager\Updates\PelicanConsole;
use ZomboidConfigManager\Updates\ServerConsole;

class ZomboidConfigRouteServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One Wings listing cache per request (or queued job).
        $this->app->scoped(ServerFiles::class);
        $this->app->scoped(OfflineCopy::class, fn () => new OfflineCopy('zomboid-config-manager'));
        $this->app->scoped(OfflineFiles::class, fn ($app) => new OfflineFiles(
            $app->make(OfflineCopy::class),
            ServerFiles::isSettingsFile(...),
            ServerFiles::isConfigDir(...),
            fn (string $path) => ServerFiles::isSettingsFile($path) || ServerFiles::isGeneratedFile($path),
        ));
        $this->app->scoped(OfflineSync::class, ZomboidOfflineSync::class);
        $this->app->bind(ServerConsole::class, PelicanConsole::class);
    }

    public function boot(): void
    {
        // Translations under zomboid-config-manager:: are registered by Pelican from lang/.
        if ($this->app->runningInConsole()) {
            $this->commands([UpdatesTickCommand::class, OfflineTickCommand::class]);
        }

        $this->app->booted(function (): void {
            $this->app->make(Schedule::class)
                ->command('zomboid-config-manager:updates-tick')
                ->everyMinute()
                ->withoutOverlapping();
            $this->app->make(Schedule::class)
                ->command('zomboid-config-manager:offline-tick')
                ->everyMinute()
                ->when(fn () => OfflineTickCommand::hasWork())
                ->withoutOverlapping(10)
                ->runInBackground();
        });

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
