<?php

namespace ZomboidConfigManager;

use Filament\Contracts\Plugin;
use Filament\Panel;
use Illuminate\Support\Facades\View;
use ZomboidConfigManager\Filament\Server\Pages\ZomboidConfigManagerPage;

class ZomboidConfigManagerPlugin implements Plugin
{
    public function getId(): string
    {
        return 'zomboid-config-manager';
    }

    public function register(Panel $panel): void
    {
        View::addNamespace('zomboid-config-manager', __DIR__ . '/../resources/views');

        if ($panel->getId() === 'server') {
            $panel->pages([
                ZomboidConfigManagerPage::class,
            ]);
        }
    }

    public function boot(Panel $panel): void
    {
        View::addNamespace('zomboid-config-manager', __DIR__ . '/../resources/views');
    }
}
