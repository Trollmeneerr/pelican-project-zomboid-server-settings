<?php

namespace ZomboidConfigManager\Filament\Server\Pages;

use App\Facades\Activity;
use App\Models\EggVariable;
use App\Models\Server;
use App\Models\ServerVariable;
use App\Models\User;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Resources\Concerns\HasTabs;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\On;
use Throwable;
use ZomboidConfigManager\Filament\Server\Pages\Concerns\InteractsWithZomboidServer;
use ZomboidConfigManager\Filament\Server\Widgets\FindModsTable;
use ZomboidConfigManager\Filament\Server\Widgets\ServerModsTable;
use ZomboidConfigManager\Filament\Server\Widgets\TestModsTable;
use ZomboidConfigManager\Support\LabeledActions;
use ZomboidConfigManager\Updates\RestartFlow;
use ZomboidConfigManager\Updates\UpdateChecker;
use ZomboidConfigManager\Updates\UpdateState;
use ZomboidConfigManager\Workshop\ModList;

/**
 * Zomboid Mods: find Workshop mods, test them, keep the server's list and load order, and handle updates.
 * A thin container: each tab renders its own table widget (ported from "Zomboid Workshop Mods" by Tevo, MIT),
 * and the Updates tab holds the update settings and status.
 */
class PzModsPage extends Page
{
    use HasTabs;
    use InteractsWithZomboidServer;

    protected static ?string $slug = 'zomboid-mods';

    protected static ?int $navigationSort = 51;

    protected static string|BackedEnum|null $navigationIcon = 'tabler-packages';

    protected ?array $listData = null;

    public static function getNavigationLabel(): string
    {
        return 'Zomboid Mods';
    }

    public function getTitle(): string
    {
        return 'Zomboid Mods';
    }

    public function mount(): void
    {
        $this->resolveSave();
        $this->loadDefaultActiveTab();
        $this->importOnFirstVisit();
        $this->listData();
        $this->noteCopy();
    }

    /** HasTabs resets pagination here; this page has none (the widgets do). */
    public function updatedActiveTab(): void {}

    protected function getHeaderActions(): array
    {
        return LabeledActions::header([$this->switchSaveAction()]);
    }

    /**
     * The first time a server opens this page, its list is created from what the selected save already runs.
     * Only .zomboid-workshop.json is written, and only for users who may change files.
     */
    protected function importOnFirstVisit(): void
    {
        if ($this->save === '' || ! $this->canWrite() || $this->isOffline()) {
            return;
        }
        $modList = app(ModList::class);
        $server = $this->zServer();
        try {
            if ($modList->exists($server)) {
                return;
            }
            $result = $modList->importCurrent($server, $this->save, $modList->load($server));
            if ($result['imported'] > 0) {
                $modList->save($server, $result['data']);
                Notification::make()->title("Imported {$result['imported']} mods from \"{$this->save}\"")->body('Your current Workshop setup is now listed under "Deployed mods". Nothing on the server changed.')->success()->send();
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected function afterWaitingChanged(): void
    {
        $this->dispatch('zcm-mods-updated');
        $this->listData = null;
    }

    protected function listData(): array
    {
        if ($this->listData === null) {
            try {
                $this->listData = app(ModList::class)->load($this->zServer());
            } catch (Throwable) {
                $this->listData = ['mods' => [], 'extra_mod_ids' => [], 'homologation' => [], 'last_apply' => null];
            }
        }

        return $this->listData;
    }

    #[On('zcm-mods-updated')]
    public function refreshBadges(): void
    {
        $this->listData = null;
    }

    protected function updateState(): array
    {
        return app(UpdateState::class)->read($this->zServer());
    }

    public function getTabs(): array
    {
        $mods = $this->listData()['mods'];
        $queued = count(array_filter($mods, fn ($e) => ($e['status'] ?? null) === 'candidate'));
        $outdated = count($this->updateState()['last_check']['mods'] ?? []);
        $phase = $this->updateState()['run']['phase'] ?? 'idle';

        return [
            'find' => Tab::make('1 · ' . trans('zomboid-config-manager::workshop.sections.find'))->icon('tabler-search'),
            'test' => Tab::make('2 · ' . trans('zomboid-config-manager::workshop.sections.test'))->icon('tabler-flask')->badge($queued ?: null)->badgeColor('warning'),
            'server' => Tab::make('3 · ' . trans('zomboid-config-manager::workshop.sections.deployed'))->icon('tabler-rocket')
                ->badge($outdated ? "{$outdated} update" . ($outdated === 1 ? '' : 's') : null)->badgeColor('warning'),
            'updates' => Tab::make('Updates')->icon('tabler-refresh')
                ->badge($phase === 'failed' ? 'failed' : ($phase !== 'idle' ? 'restarting' : null))->badgeColor($phase === 'failed' ? 'danger' : 'info'),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            ...$this->offlineCallouts(),
            Callout::make('The game server node did not answer')
                ->description(fn () => $this->nodeError)
                ->danger()
                ->visible(fn () => $this->nodeError !== null),
            Callout::make('This is not the save the server boots')
                ->description(fn () => "You are editing {$this->save}, but the server boots {$this->eggSave}. \"Save to server\" writes to {$this->save}.")
                ->warning()
                ->visible(fn () => $this->save !== '' && $this->save !== $this->eggSave),
            $this->getTabsContentComponent(),
            $this->updatesSection()->visible(fn () => $this->activeTab === 'updates'),
        ]);
    }

    protected function getFooterWidgets(): array
    {
        if ($this->save === '' && $this->nodeError !== null) {
            return [];
        }

        return match ($this->activeTab) {
            'updates' => [],
            'test' => [TestModsTable::class],
            'server' => [ServerModsTable::class],
            default => [FindModsTable::class],
        };
    }

    public function getWidgetData(): array
    {
        return ['save' => $this->save];
    }

    /* ------------------------------------------------------------------ Updates tab */

    protected function updatesSection(): Section
    {
        return Section::make('Automatic game updates')
            ->description('Game updates can install themselves: players get a warning in game, then the server saves and restarts. Mods are never updated on their own: you get a panel notification and press "Update mods now" when it suits you.')
            ->schema([
                Text::make(fn () => $this->settingsLine()),
                Text::make(fn () => $this->statusLine()),
                Text::make(fn () => $this->lastCheckLine()),
                Callout::make('AUTO_UPDATE is off')
                    ->description('This server\'s AUTO_UPDATE startup variable is not 1, so a restart does not download game or mod updates. Automatic updates and "Update mods now" wait until it is on.')
                    ->warning()
                    ->visible(fn () => ! RestartFlow::autoUpdateVariableOk($this->zServer())),
                Actions::make(LabeledActions::row([
                    $this->settingsAction(),
                    $this->checkNowAction(),
                    $this->enableAutoUpdateAction(),
                    $this->acknowledgeAction(),
                ])),
            ]);
    }

    protected function settingsLine(): string
    {
        $s = $this->updateState()['settings'];

        return ($s['game_auto'] ? 'Game updates: automatic' : 'Game updates: off')
            . " · Warning: {$s['warn_minutes']} min · Checked every {$s['check_minutes']} min";
    }

    protected function statusLine(): string
    {
        $run = $this->updateState()['run'];

        return match ($run['phase'] ?? 'idle') {
            'warning' => 'Now: players have been warned, restart at ' . Carbon::createFromTimestamp((int) $run['restart_at'])->toTimeString() . ' for a ' . ($run['reason'] ?? 'game') . ' update.',
            'verifying' => 'Now: restarted for a ' . ($run['reason'] ?? 'game') . ' update, checking it installed.',
            'failed' => 'Stopped: the last update restart did not complete (' . ($run['failed_reason'] ?? 'unknown reason') . '). Nothing restarts automatically until you clear this.',
            default => 'Now: idle.',
        };
    }

    protected function lastCheckLine(): string
    {
        $last = $this->updateState()['last_check'];
        if (! $last) {
            return 'Not checked yet. The first check runs within a few minutes, or press "Check now".';
        }

        return 'Last check ' . Carbon::createFromTimestamp((int) $last['at'])->diffForHumans() . ': ' . $last['note'];
    }

    protected function settingsAction(): Action
    {
        return Action::make('updateSettings')
            ->label('Update settings')
            ->icon('tabler-settings')
            ->visible(fn () => $this->canChangeUpdates())
            ->fillForm(fn () => $this->updateState()['settings'])
            ->schema([
                Toggle::make('game_auto')
                    ->label('Install game updates automatically')
                    ->helperText('Warns players, saves, restarts and checks the new build installed. If it did not, this switches itself off and you get a notification.'),
                Select::make('warn_minutes')->label('Warning before the restart')->options([1 => '1 minute', 2 => '2 minutes', 5 => '5 minutes', 10 => '10 minutes', 15 => '15 minutes', 30 => '30 minutes'])->required()->native(false),
                Select::make('check_minutes')->label('Check for updates every')->options([1 => '1 minute', 5 => '5 minutes', 10 => '10 minutes', 15 => '15 minutes', 30 => '30 minutes', 60 => '60 minutes'])->required()->native(false),
            ])
            ->action(fn (array $data) => $this->saveUpdateSettings($data));
    }

    /** Automatic game updates restart the server, so changing them needs the restart permission too. */
    protected function canChangeUpdates(): bool
    {
        return $this->canWrite() && $this->canRestart();
    }

    protected function canCheckNow(): bool
    {
        return $this->canWrite();
    }

    protected function saveUpdateSettings(array $data): void
    {
        abort_unless($this->canChangeUpdates(), 403);
        try {
            app(UpdateState::class)->mutate($this->zServer(), function (array $st) use ($data) {
                $st['settings'] = [
                    'game_auto' => (bool) ($data['game_auto'] ?? false),
                    'warn_minutes' => (int) ($data['warn_minutes'] ?? 5),
                    'check_minutes' => (int) ($data['check_minutes'] ?? 5),
                ];

                return $st;
            });
            Notification::make()->title('Update settings saved')->success()->send();
        } catch (\RuntimeException $e) {
            Notification::make()->title('Settings not saved')->body($e->getMessage())->warning()->send();
        }
    }

    protected function checkNowAction(): Action
    {
        return Action::make('checkNow')
            ->label('Check now')
            ->icon('tabler-zoom-check')
            ->color('gray')
            ->visible(fn () => ! $this->isOffline() && $this->canCheckNow())
            ->action(function () {
                abort_unless($this->canCheckNow(), 403);
                try {
                    $result = app(UpdateChecker::class)->check($this->zServer(), true);
                    app(UpdateState::class)->mutate($this->zServer(), function (array $st) use ($result) {
                        $st['last_check'] = ['at' => time(), 'game' => $result['game'], 'mods' => $result['mods'], 'missing' => $result['missing'], 'degraded' => $result['degraded'], 'note' => $result['note']];

                        return $st;
                    });
                    Notification::make()->title('Update check')->body($result['note'])->status($result['degraded'] ? 'warning' : 'success')->send();
                } catch (Throwable $e) {
                    report($e);
                    Notification::make()->title('Could not check for updates')->danger()->send();
                }
            });
    }

    /**
     * Root admins may always switch AUTO_UPDATE on. The owner only when the egg lets users see and edit the
     * variable (an admin can lock it), and nobody when the egg's own rules would reject "1".
     */
    public static function mayEnableAutoUpdate(?User $user, Server $server, ?EggVariable $variable): bool
    {
        if ($user === null || $variable === null) {
            return false;
        }
        $isRoot = $user->exists && $user->isRootAdmin();
        $isOwner = (int) $server->owner_id === (int) $user->id;
        if (! $isRoot && ! ($isOwner && $variable->user_editable && $variable->user_viewable)) {
            return false;
        }
        $rules = $variable->rules ?? [];

        return ! Validator::make(['variable_value' => '1'], ['variable_value' => $rules])->fails();
    }

    protected function autoUpdateVariable(): ?EggVariable
    {
        return $this->zServer()->variables()->where('env_variable', 'AUTO_UPDATE')->first();
    }

    protected function enableAutoUpdateAction(): Action
    {
        return Action::make('enableAutoUpdate')
            ->label('Turn on AUTO_UPDATE')
            ->icon('tabler-toggle-right')
            ->color('warning')
            ->visible(fn () => ! RestartFlow::autoUpdateVariableOk($this->zServer()) && static::mayEnableAutoUpdate(auth()->user(), $this->zServer(), $this->autoUpdateVariable()))
            ->requiresConfirmation()
            ->modalDescription('Sets the AUTO_UPDATE startup variable to 1, so every start or restart lets SteamCMD download game and mod updates.')
            ->action(function () {
                $server = $this->zServer();
                $variable = $this->autoUpdateVariable();
                abort_unless(static::mayEnableAutoUpdate(auth()->user(), $server, $variable), 403);
                $old = $variable->server_value;
                DB::transaction(function () use ($server, $variable, $old) {
                    ServerVariable::query()->updateOrCreate(['server_id' => $server->id, 'variable_id' => $variable->id], ['variable_value' => '1']);
                    Activity::event('server:startup.edit')->property(['variable' => 'AUTO_UPDATE', 'old' => $old, 'new' => '1'])->log();
                });
                $server->unsetRelation('variables');
                Notification::make()->title('AUTO_UPDATE is on')->success()->send();
            });
    }

    protected function acknowledgeAction(): Action
    {
        return Action::make('acknowledgeFailed')
            ->label('Clear the stopped state')
            ->icon('tabler-circle-check')
            ->color('gray')
            ->visible(fn () => $this->canChangeUpdates() && ($this->updateState()['run']['phase'] ?? 'idle') === 'failed')
            ->action(function () {
                abort_unless($this->canChangeUpdates(), 403);
                try {
                    app(RestartFlow::class)->acknowledge($this->zServer());
                    Notification::make()->title('Cleared. Automatic checks continue.')->success()->send();
                } catch (\RuntimeException $e) {
                    Notification::make()->title('Not cleared')->body($e->getMessage())->warning()->send();
                }
            });
    }
}
