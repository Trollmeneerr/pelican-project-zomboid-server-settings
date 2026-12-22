<?php

namespace ZomboidConfigManager\Filament\Server\Pages;

use App\Repositories\Daemon\DaemonServerRepository;
use BackedEnum;
use Filament\Actions\Action;
use Illuminate\Support\Str;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Filament\Schemas\Schema;
use Filament\Schemas\Components\Grid;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Livewire\Attributes\Locked;
use Throwable;
use ZomboidConfigManager\Filament\Server\Pages\Concerns\InteractsWithZomboidServer;
use ZomboidConfigManager\Services\Defaults;
use ZomboidConfigManager\Services\ZomboidLuaSerializer;
use ZomboidConfigManager\Support\IniCodec;
use ZomboidConfigManager\Support\LabeledActions;
use ZomboidConfigManager\Support\Names;

/** Zomboid Overview: which save boots, a short summary of it, things to fix, and save management (create, copy, make active, delete). */
class PzOverviewPage extends Page
{
    use InteractsWithZomboidServer;

    protected string $view = 'zomboid-config-manager::overview';

    protected static ?string $slug = 'zomboid-config';

    protected static ?int $navigationSort = 50;

    protected static string|BackedEnum|null $navigationIcon = 'tabler-biohazard';

    #[Locked]
    public array $summary = [];

    public ?string $power = null;

    public static function getNavigationLabel(): string
    {
        return 'Zomboid';
    }

    public function getTitle(): string
    {
        return 'Project Zomboid';
    }

    public function getSubheading(): ?string
    {
        return $this->save !== '' ? "Editing the world save \"{$this->save}\"." : null;
    }

    public function mount(): void
    {
        $this->load();
    }

    protected function load(): void
    {
        $this->summary = [];
        if (! $this->resolveSave() || $this->save === '') {
            $this->noteCopy();

            return;
        }

        $server = $this->zServer();
        $ini = IniCodec::parse($this->repo()->readIniRaw($server, $this->save));
        $split = fn (string $key) => array_values(array_filter(array_map('trim', explode(';', (string) ($ini[$key] ?? ''))), fn ($v) => $v !== ''));

        $regionsRaw = app(\ZomboidConfigManager\Support\ServerFiles::class)->read($server, $this->repo()->configDir($server) . '/' . Names::save($this->save) . '_spawnregions.lua');
        $regions = $regionsRaw !== '' ? app(ZomboidLuaSerializer::class)->parseSpawnRegions($regionsRaw) : Defaults::spawnRegions();
        $enabled = array_filter($regions, fn ($r) => ($r['enabled'] ?? true) !== false);
        $spawnPoint = trim((string) ($ini['SpawnPoint'] ?? ''));

        $this->summary = [
            'name' => (string) ($ini['PublicName'] ?? ''),
            'maxPlayers' => (string) ($ini['MaxPlayers'] ?? ''),
            'pvp' => strtolower((string) ($ini['PVP'] ?? '')) === 'true',
            'open' => strtolower((string) ($ini['Open'] ?? 'true')) === 'true',
            'public' => strtolower((string) ($ini['Public'] ?? '')) === 'true',
            'password' => trim((string) ($ini['Password'] ?? '')) !== '',
            'mods' => count($split('Mods')),
            'workshop' => count($split('WorkshopItems')),
            'maps' => $split('Map') ?: ['Muldraugh, KY'],
            'regions' => count($enabled),
            'regionNames' => array_slice(array_map(fn ($r) => (string) ($r['name'] ?? ''), array_values($enabled)), 0, 6),
            'forcedSpawn' => $spawnPoint !== '' && $spawnPoint !== '0,0,0' ? $spawnPoint : null,
            'dir' => $this->repo()->configDir($server),
        ];
        $this->noteCopy();
    }

    /** Called by wire:init so a slow node never delays the page. */
    public function loadPower(): void
    {
        try {
            $details = app(DaemonServerRepository::class)->setServer($this->zServer())->getDetails();
            $state = is_array($details) ? ($details['state'] ?? $details['attributes']['current_state'] ?? null) : ($details->state ?? null);
            $this->power = $state ? strtolower((string) $state) : 'unknown';
        } catch (Throwable) {
            $this->power = 'unknown';
        }
    }

    /** @return array<int, array{ok: bool, title: string, detail: string, level?: string}> */
    public function checks(): array
    {
        if ($this->nodeError !== null) {
            return [];
        }
        if ($this->saves === []) {
            return [['ok' => false, 'title' => 'No world saves yet', 'detail' => 'Create one below. The server makes a default save the first time it starts, too.']];
        }

        $out = [];
        $bootExists = in_array($this->eggSave, $this->saves, true);
        $out[] = $bootExists
            ? ['ok' => true, 'title' => "The server boots \"{$this->eggSave}\"", 'detail' => 'Set by the ' . \ZomboidConfigManager\Services\SaveRepository::serverNameVariable() . ' variable on the Startup page.']
            : ['ok' => false, 'title' => "The server boots \"{$this->eggSave}\", which has no config yet", 'detail' => 'Use "Make active" to copy the save you are editing into it, or create a save with that name.'];

        if ($this->save !== $this->eggSave && $bootExists) {
            $out[] = ['ok' => false, 'level' => 'info', 'title' => "You are editing \"{$this->save}\", not the save the server boots", 'detail' => 'Changes here only take effect if you make this save active, or switch to the boot save.'];
        }
        if (($this->summary['regions'] ?? 1) === 0 && empty($this->summary['forcedSpawn'])) {
            $out[] = ['ok' => false, 'title' => 'No spawn regions are enabled', 'detail' => 'New players will have nowhere to spawn. Enable a town on Spawns & Map.'];
        }
        if (! empty($this->summary['forcedSpawn'])) {
            $out[] = ['ok' => true, 'level' => 'info', 'title' => 'Everyone spawns at ' . $this->summary['forcedSpawn'], 'detail' => 'A forced spawn point overrides the spawn regions. Clear it on Spawns & Map.'];
        }

        return $out;
    }

    /** @return array<int, array{url: string, icon: string, title: string, text: string}> */
    public function offlineNotice(Schema $schema): Schema
    {
        return $schema->components($this->offlineCallouts());
    }

    /** The tiles at the top of the page. */
    public function stats(Schema $schema): Schema
    {
        $s = $this->summary;
        if (! $s) {
            return $schema->components([]);
        }
        $count = fn (int $n, string $word): string => $n . ' ' . Str::plural($word, $n);

        return $schema->components([
            Grid::make(['default' => 2, 'xl' => 4])->schema([
                Stat::make('Server', $s['name'] !== '' ? $s['name'] : $this->save)
                    ->columnSpan(['default' => 2, 'xl' => 1])
                    ->description('Status: ' . ($this->power === null ? 'checking…' : ucfirst($this->power))),
                Stat::make('Players', $s['maxPlayers'] !== '' ? $s['maxPlayers'] . ' max' : 'Default')
                    ->description(($s['pvp'] ? 'PVP on' : 'PVP off') . ' · ' . ($s['open'] ? 'open join' : 'whitelist') . ($s['password'] ? ' · password' : '') . ($s['public'] ? ' · listed' : '')),
                Stat::make('Mods', $count((int) $s['mods'], 'mod'))
                    ->description($count((int) $s['workshop'], 'workshop item') . ' · ' . $count(count($s['maps']), 'map')),
                Stat::make('Spawns', $s['forcedSpawn'] ? 'Forced point' : $count((int) $s['regions'], 'region'))
                    ->columnSpan(['default' => 2, 'xl' => 1])
                    ->description($s['forcedSpawn'] ?: implode(', ', $s['regionNames'])),
            ]),
        ]);
    }

    public function links(): array
    {
        $links = [
            ['url' => PzServerSettingsPage::getUrl(), 'icon' => 'tabler-server-cog', 'title' => 'Server settings', 'text' => 'Name, password, PVP, safehouses, network and anti-cheat.'],
            ['url' => PzSandboxPage::getUrl(), 'icon' => 'tabler-skull', 'title' => 'Sandbox', 'text' => 'Zombies, loot, world, XP, mod options and the starter kit.'],
            ['url' => PzSpawnsPage::getUrl(), 'icon' => 'tabler-map-pin', 'title' => 'Spawns & map', 'text' => 'Spawn towns, custom spawn pins on the map, modded maps.'],
        ];
        if ($url = $this->manageModsUrl()) {
            $links[] = ['url' => $url, 'icon' => 'tabler-puzzle', 'title' => 'Zomboid Mods', 'text' => 'Workshop items, load order and updates.'];
        }

        return $links;
    }

    protected function getHeaderActions(): array
    {
        return LabeledActions::header([
            $this->switchSaveAction(),
            Action::make('create')
                ->label('New save')
                ->icon('tabler-plus')
                ->visible(fn () => ! $this->isOffline() && $this->canWrite() && $this->nodeError === null)
                ->modalHeading('New world save')
                ->modalDescription('Creates <name>.ini, _SandboxVars.lua, _spawnregions.lua and _spawnpoints.lua in the server config folder.')
                ->modalSubmitActionLabel('Create')
                ->modalWidth('lg')
                ->fillForm(fn () => ['source' => $this->saves === [] ? 'default' : 'copy', 'from' => $this->save, 'name' => $this->suggestName($this->saves === [] ? 'default' : 'copy', $this->save)])
                ->schema([
                    Radio::make('source')
                        ->label('Start from')
                        ->options(fn () => array_filter([
                            'default' => 'Build 42 defaults',
                            'goobers' => 'Goobers preset',
                            'copy' => $this->saves !== [] ? 'A copy of an existing save' : null,
                        ]))
                        ->live()
                        ->afterStateUpdated(fn ($state, Get $get, Set $set) => $set('name', $this->suggestName((string) $state, (string) $get('from'))))
                        ->required(),
                    Select::make('from')
                        ->label('Copy of')
                        ->options(fn () => array_combine($this->saves, $this->saves))
                        ->visible(fn (Get $get) => $get('source') === 'copy')
                        ->required(fn (Get $get) => $get('source') === 'copy')
                        ->live()
                        ->afterStateUpdated(fn ($state, Set $set) => $set('name', $this->suggestName('copy', (string) $state)))
                        ->native(false),
                    TextInput::make('name')
                        ->label('Save name')
                        ->required()
                        ->maxLength(64)
                        ->regex('/^[A-Za-z0-9_\-.]+$/')
                        ->validationMessages(['regex' => 'Use letters, numbers, dots, dashes and underscores only.'])
                        ->helperText(fn () => "To have the server boot it, name it \"{$this->eggSave}\" or use Make active afterwards."),
                ])
                ->action(function (array $data) {
                    $name = Names::save($data['name']);
                    if (in_array($name, $this->saves, true)) {
                        Notification::make()->title("A save named \"{$name}\" already exists")->danger()->send();

                        return;
                    }
                    try {
                        $created = $this->repo()->create($this->zServer(), $name, $data['source'] === 'copy' ? (string) $data['from'] : null, (string) $data['source']);
                    } catch (Throwable $e) {
                        $this->notifyError('Save not created', $e);

                        return;
                    }
                    $this->selectSave($created);
                    Notification::make()->title("Created \"{$created}\"")->success()->send();
                    $this->reloadPage();
                }),
            Action::make('promote')
                ->label('Make active')
                ->icon('tabler-player-play')
                ->color('gray')
                ->visible(fn () => ! $this->isOffline() && $this->canWrite() && $this->save !== '' && $this->save !== $this->eggSave)
                ->requiresConfirmation()
                ->modalHeading(fn () => "Copy \"{$this->save}\" into the boot save \"{$this->eggSave}\"?")
                ->modalDescription(fn () => in_array($this->eggSave, $this->saves, true)
                    ? "This overwrites the settings, sandbox and spawns of \"{$this->eggSave}\". The world itself (map, players) is not touched. Restart the server afterwards."
                    : "Creates \"{$this->eggSave}\" from this save. Restart the server afterwards.")
                ->modalSubmitActionLabel('Copy and make active')
                ->action(function () {
                    try {
                        $this->repo()->copy($this->zServer(), $this->save, $this->eggSave);
                    } catch (Throwable $e) {
                        $this->notifyError('Not copied', $e);

                        return;
                    }
                    $this->selectSave($this->eggSave);
                    Notification::make()->title("\"{$this->eggSave}\" now has the settings of \"{$this->save}\"")->body('Restart the server to load them.')->success()->send();
                    $this->reloadPage();
                }),
            ActionGroup::make([
                $this->modeAction(),
                Action::make('reload')
                    ->label('Reload from server')
                    ->icon('tabler-refresh')
                    ->action(fn () => $this->reloadFromServer()),
                Action::make('delete')
                    ->label('Delete this save')
                    ->icon('tabler-trash')
                    ->color('danger')
                    ->visible(fn () => ! $this->isOffline() && $this->can(['file.delete']) && $this->save !== '')
                    ->requiresConfirmation()
                    ->modalHeading(fn () => "Delete the config files of \"{$this->save}\"?")
                    ->modalDescription(fn () => ($this->save === $this->eggSave ? 'This is the save the server boots; the game recreates default config files on the next start. ' : '')
                        . 'Deletes the .ini, _SandboxVars.lua, _spawnregions.lua and _spawnpoints.lua files. The world map and players are kept.')
                    ->modalSubmitActionLabel('Delete')
                    ->action(function () {
                        try {
                            $this->repo()->delete($this->zServer(), $this->save);
                        } catch (Throwable $e) {
                            $this->notifyError('Not deleted', $e);

                            return;
                        }
                        session()->forget($this->saveSessionKey());
                        Notification::make()->title("Deleted \"{$this->save}\"")->success()->send();
                        $this->reloadPage();
                    }),
            ])->label('More')->color('gray')->icon('tabler-dots-vertical'),
        ]);
    }

    private function suggestName(string $source, string $from): string
    {
        $base = match ($source) {
            'goobers' => 'Goobers',
            'copy' => ($from !== '' ? $from : 'Save') . '_copy',
            default => $this->eggSave,
        };
        $name = $base;
        for ($i = 2; in_array($name, $this->saves, true); $i++) {
            $name = "{$base}_{$i}";
        }

        return $name;
    }
}
