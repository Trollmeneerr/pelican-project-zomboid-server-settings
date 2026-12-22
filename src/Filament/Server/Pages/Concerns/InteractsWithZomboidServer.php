<?php

namespace ZomboidConfigManager\Filament\Server\Pages\Concerns;

use App\Models\Server;
use App\Repositories\Daemon\DaemonServerRepository;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Livewire\Attributes\Locked;
use Throwable;
use ZomboidConfigManager\Services\SaveRepository;
use ZomboidConfigManager\Support\Access;
use ZomboidConfigManager\Support\ServerFiles;

/**
 * Shared by the four Zomboid pages: access rules, the selected save (kept in the session per server so every
 * page edits the same one), Easy/Expert mode (session), and the save switcher / mode / restart actions.
 */
trait InteractsWithZomboidServer
{
    use ShowsOfflineState;

    #[Locked]
    public string $save = '';

    #[Locked]
    public array $saves = [];

    #[Locked]
    public string $eggSave = 'Pelican';

    #[Locked]
    public ?string $nodeError = null;

    /** Zomboid servers only, readable files required, and never while installing/transferring. */
    public static function canAccess(): bool
    {
        $server = Filament::getTenant();

        return $server instanceof Server
            && ! $server->isInConflictState()
            && Access::isZomboidServer($server)
            && Access::allows($server, auth()->user(), ['file.read-content']);
    }

    protected function zServer(): Server
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return $server;
    }

    protected function server(): Server
    {
        return $this->zServer();
    }

    protected function can(array $permissions): bool
    {
        return Access::allows($this->zServer(), auth()->user(), $permissions);
    }

    protected function canWrite(): bool
    {
        return $this->can(['file.create', 'file.update']);
    }

    protected function canRestart(): bool
    {
        return $this->can(['control.restart']);
    }

    protected function repo(): SaveRepository
    {
        return app(SaveRepository::class);
    }

    /** Lists the saves and picks the one this session works on. Returns false when the node cannot be reached. */
    protected function resolveSave(): bool
    {
        $server = $this->zServer();
        $this->eggSave = $this->repo()->eggSaveName($server);
        $this->sendWaiting();
        $found = $this->repo()->discover($server);

        if ($found['unreachable']) {
            $this->nodeError = $this->isOffline() ? $found['error'] : 'The game server node did not answer' . ($found['error'] !== '' ? ': ' . $found['error'] : '.') . ' The config files cannot be read until it is reachable again.';
            $this->saves = [];
            $this->save = '';

            return false;
        }

        $this->nodeError = null;
        $this->saves = $found['saves'];
        $wanted = (string) session($this->saveSessionKey(), '');
        $this->save = in_array($wanted, $this->saves, true) ? $wanted : ($this->repo()->pickDefault($this->saves, $this->eggSave) ?? '');
        if ($this->save !== '') {
            session([$this->saveSessionKey() => $this->save]);
        }

        return true;
    }

    protected function filesChanged(): void
    {
        app(ServerFiles::class)->forgetServer($this->zServer());
    }

    protected function afterWaitingChanged(): void
    {
        if (method_exists($this, 'load')) {
            $this->load();
        }
    }

    protected function saveSessionKey(): string
    {
        return 'zcm.' . $this->zServer()->uuid . '.save';
    }

    protected function selectSave(string $save): void
    {
        session([$this->saveSessionKey() => $save]);
    }

    public function isExpert(): bool
    {
        return session('zcm.mode', 'easy') === 'expert';
    }

    protected function reloadPage(): void
    {
        $this->redirect(static::getUrl(), navigate: true);
    }

    /* ------------------------------------------------------------------ shared actions */

    protected function switchSaveAction(): Action
    {
        return Action::make('switchSave')
            ->label(fn () => $this->save !== '' ? 'Save: ' . $this->save : 'No save')
            ->icon('tabler-world')
            ->color('gray')
            ->visible(fn () => $this->saves !== [])
            ->tooltip('Which world save these pages edit')
            ->modalHeading('Edit a different world save')
            ->modalDescription(fn () => 'The server boots the save named after its ' . \ZomboidConfigManager\Services\SaveRepository::serverNameVariable() . " variable ({$this->eggSave}).")
            ->modalSubmitActionLabel('Open')
            ->modalWidth('md')
            ->fillForm(fn () => ['save' => $this->save])
            ->schema([
                Select::make('save')
                    ->label('World save')
                    ->options(fn () => collect($this->saves)->mapWithKeys(fn ($s) => [$s => $s === $this->eggSave ? "{$s} (boots)" : $s])->all())
                    ->required()
                    ->native(false),
            ])
            ->action(function (array $data) {
                if (in_array($data['save'], $this->saves, true)) {
                    $this->selectSave($data['save']);
                    $this->reloadPage();
                }
            });
    }

    protected function modeAction(): Action
    {
        return Action::make('mode')
            ->label(fn () => $this->isExpert() ? 'Expert mode' : 'Easy mode')
            ->icon(fn () => $this->isExpert() ? 'tabler-adjustments-alt' : 'tabler-wand')
            ->color('gray')
            ->tooltip(fn () => $this->isExpert() ? 'Showing every setting and the raw file editors. Click for the short list.' : 'Showing the common settings. Click for every setting and the raw file editors.')
            ->action(function () {
                session(['zcm.mode' => $this->isExpert() ? 'easy' : 'expert']);
                $this->reloadPage();
            });
    }

    protected function restartServer(): ?string
    {
        try {
            app(DaemonServerRepository::class)->setServer($this->zServer())->power('restart');

            return null;
        } catch (Throwable $e) {
            report($e);

            return 'The restart command was not accepted by the node.';
        }
    }

    /** Sends the standard "saved" notification; $restart also restarts the server. */
    protected function notifySaved(string $what, bool $restart, array $warnings = []): void
    {
        if (! $this->reachedServer()) {
            return;
        }
        if ($restart && ($w = $this->restartServer())) {
            $warnings[] = $w;
        }

        Notification::make()
            ->title($restart ? "Saved {$what}, restarting the server" : "Saved {$what}")
            ->body($warnings ? implode("\n", $warnings) : ($restart ? null : 'Restart the server to apply the changes.'))
            ->status($warnings ? 'warning' : 'success')
            ->send();
    }

    protected function notifyError(string $title, Throwable $e): void
    {
        report($e);
        Notification::make()
            ->title($title)
            ->body($e instanceof \InvalidArgumentException || $e instanceof \RuntimeException ? $e->getMessage() : 'The game server node did not accept the change (' . class_basename($e) . ').')
            ->danger()
            ->persistent()
            ->send();
    }

    public function manageModsUrl(): ?string
    {
        try {
            return \ZomboidConfigManager\Filament\Server\Pages\PzModsPage::getUrl();
        } catch (Throwable) {
            return null;
        }
    }
}
