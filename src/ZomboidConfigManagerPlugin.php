<?php

namespace ZomboidConfigManager;

use App\Contracts\Plugins\HasPluginSettings;
use App\Traits\EnvironmentWriterTrait;
use Filament\Contracts\Plugin;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\View\PanelsRenderHook;
use ZomboidConfigManager\Filament\Server\Pages\PzModsPage;
use ZomboidConfigManager\Filament\Server\Pages\PzOverviewPage;
use ZomboidConfigManager\Filament\Server\Pages\PzSandboxPage;
use ZomboidConfigManager\Filament\Server\Pages\PzServerSettingsPage;
use ZomboidConfigManager\Filament\Server\Pages\PzSpawnsPage;
use ZomboidConfigManager\Filament\Server\Widgets\FindModsTable;
use ZomboidConfigManager\Filament\Server\Widgets\ServerModsTable;
use ZomboidConfigManager\Filament\Server\Widgets\TestModsTable;
use ZomboidConfigManager\Support\LabeledActions;
use ZomboidConfigManager\Support\OfflineCopy;
use ZomboidConfigManager\Support\OfflineTick;

class ZomboidConfigManagerPlugin implements HasPluginSettings, Plugin
{
    use EnvironmentWriterTrait;

    public const VERSION = '3.4.0';

    public function getId(): string
    {
        return 'zomboid-config-manager';
    }

    public function register(Panel $panel): void
    {
        if ($panel->getId() === 'server') {
            $panel->pages([
                PzOverviewPage::class,
                PzModsPage::class,
                PzServerSettingsPage::class,
                PzSandboxPage::class,
                PzSpawnsPage::class,
            ]);
            $panel->widgets([FindModsTable::class, TestModsTable::class, ServerModsTable::class]);
            $panel->renderHook(PanelsRenderHook::HEAD_END, fn () => LabeledActions::styles());
        }
    }

    public function boot(Panel $panel): void {}

    public function getSettingsForm(): array
    {
        return [
            TextInput::make('steam_api_key')
                ->label('Steam Web API key')
                ->password()
                ->revealable()
                ->placeholder(fn () => filled(config('zomboid-config-manager.steam_api_key')) ? 'A key is saved. Type a new one to replace it.' : null)
                ->helperText('Only needed for searching the Workshop inside the panel. Get one at steamcommunity.com/dev/apikey.'),
            Toggle::make('offline_copy')
                ->label('Keep a copy for when servers are offline')
                ->helperText('For every Project Zomboid server on this panel. Pages then open from the copy while a server is offline, and saved changes are sent once it is back. A copy is made the first time a server is online. Copies are encrypted, because settings files can hold passwords.'),
        ];
    }

    /** The saved key is never sent back to the browser. */
    public function getSettingsFormData(): array
    {
        return ['steam_api_key' => '', 'offline_copy' => (bool) config('zomboid-config-manager.offline_copy')];
    }

    public function saveSettings(array $data): void
    {
        $key = trim((string) ($data['steam_api_key'] ?? ''));
        if ($key !== '') {
            $this->writeToEnvironment(['ZCM_STEAM_API_KEY' => $key]);
        }

        $offline = (bool) ($data['offline_copy'] ?? false);
        if ($offline !== (bool) config('zomboid-config-manager.offline_copy')) {
            if (! $offline && ($n = app(OfflineCopy::class)->serversWaiting()) > 0) {
                Notification::make()->title('Offline copies stay on')->body("{$n} server(s) still have changes waiting. Send or cancel those first, then turn this off.")->warning()->persistent()->send();

                return;
            }
            $this->writeToEnvironment(['ZCM_OFFLINE_COPY' => $offline ? 'true' : 'false']);
            config(['zomboid-config-manager.offline_copy' => $offline]);
            app(OfflineTick::class)->tidy();
        }

        Notification::make()->title('Settings saved')->success()->send();
    }
}
