<?php

namespace ZomboidConfigManager;

use Filament\Contracts\Plugin;
use Filament\Panel;
use ZomboidConfigManager\Filament\Server\Pages\PzOverviewPage;
use ZomboidConfigManager\Filament\Server\Pages\PzSandboxPage;
use ZomboidConfigManager\Filament\Server\Pages\PzServerSettingsPage;
use ZomboidConfigManager\Filament\Server\Pages\PzSpawnsPage;

class ZomboidConfigManagerPlugin implements Plugin
{
    public const VERSION = '3.0.0';

    public function getId(): string
    {
        return 'zomboid-config-manager';
    }

    public function register(Panel $panel): void
    {
        if ($panel->getId() === 'server') {
            $panel->pages([
                PzOverviewPage::class,
                PzServerSettingsPage::class,
                PzSandboxPage::class,
                PzSpawnsPage::class,
            ]);
        }
    }

    public function boot(Panel $panel): void {}
}
