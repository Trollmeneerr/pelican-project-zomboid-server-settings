<?php

namespace ZomboidConfigManager\Filament\Server\Pages\Concerns;

use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Livewire\Attributes\Locked;
use ZomboidConfigManager\Support\LabeledActions;
use ZomboidConfigManager\Support\OfflineFiles;
use ZomboidConfigManager\Support\OfflineSync;

/** The "server offline" and "waiting changes" notices, and sending what waits when a page opens or saves. */
trait ShowsOfflineState
{
    /** The form on screen was filled from the saved copy, not from the server. */
    #[Locked]
    public bool $fromCopy = false;

    #[Locked]
    public ?int $copyAt = null;

    protected function offlineFiles(): OfflineFiles
    {
        return app(OfflineFiles::class);
    }

    protected function offlineSync(): OfflineSync
    {
        return app(OfflineSync::class);
    }

    protected function isOffline(): bool
    {
        return $this->offlineFiles()->offline($this->server());
    }

    /** Before a page reads its files: send what was waiting, if the machine is back. */
    protected function sendWaiting(): void
    {
        $server = $this->server();
        if ($this->offlineSync()->canSend($server) && ! $this->isOffline()) {
            $this->announceSent($this->offlineSync()->send($server));
            $this->filesChanged();
        }
    }

    /** For a page that remembers what it read earlier in the request. */
    protected function filesChanged(): void {}

    /** After a page has read its files. */
    protected function noteCopy(): void
    {
        $this->fromCopy = $this->isOffline();
        $this->copyAt = $this->fromCopy ? $this->offlineFiles()->servedAt($this->server()) : null;
    }

    /** The Reload button: ask the machine again now, also when it did not answer a moment ago. */
    protected function reloadFromServer(): void
    {
        if ($this->offlineSync()->enabled()) {
            $this->offlineFiles()->probe($this->server());
        }
        $this->load();
    }

    /** Before a save: a form filled from a copy is compared with the server's file, never written over it. */
    protected function beforeSave(): void
    {
        if ($this->fromCopy) {
            $this->offlineFiles()->hold($this->server());
        }
    }

    /** After a save. True when the change is on the server; otherwise the person has been told what happens next. */
    protected function reachedServer(bool $quiet = false): bool
    {
        $server = $this->server();
        $this->offlineFiles()->release($server);
        if (! $this->offlineSync()->canSend($server)) {
            return true;
        }
        if (! $this->isOffline()) {
            $result = $this->offlineSync()->send($server);
            $this->filesChanged();
            if ($result['sent'] !== [] && $result['clashes'] === [] && $result['failed'] === []) {
                return true;
            }
            if ($result['clashes'] !== [] || $result['failed'] !== []) {
                $this->announceSent($result);

                return false;
            }
        }
        if (! $quiet) {
            Notification::make()->title('Saved, waiting for the server')
                ->body('The server is offline. Your changes are sent by themselves as soon as it is back.')->info()->send();
        }

        return false;
    }

    private function announceSent(array $result): void
    {
        if ($result['sent'] !== []) {
            Notification::make()->title('Waiting changes sent')->body(implode(', ', $result['sent']) . '. ' . $this->appliesWhen())->success()->send();
        }
        if ($result['clashes'] !== []) {
            Notification::make()->title('Your choice is needed')->body(implode(', ', $result['clashes']) . ' also changed on the server. Nothing was overwritten: open the waiting changes to choose.')->warning()->send();
        }
        if ($result['failed'] !== []) {
            Notification::make()->title('Not sent yet')->body('The server did not accept: ' . implode(', ', $result['failed']) . '. It is tried again every minute.')->warning()->send();
        }
    }

    /** What it takes for sent changes to work in the game. */
    protected function appliesWhen(): string
    {
        return 'Restart the server to apply them.';
    }

    protected function saveLabel(): string
    {
        return $this->isOffline() ? 'Save and sync later' : 'Save';
    }

    /** @return array<Callout> */
    protected function offlineCallouts(): array
    {
        return [
            Callout::make(fn () => $this->copyAt === null ? 'Server offline' : 'Server offline, showing the copy from ' . $this->clock($this->copyAt))
                ->description(fn () => $this->canWrite()
                    ? 'You can still change settings. They are sent by themselves as soon as the server is back.'
                    : 'You see the settings as they were then.')
                ->warning()
                ->visible(fn () => $this->fromCopy && $this->isOffline()),
            Callout::make(fn () => $this->waitingHeading())
                ->description(fn () => implode(', ', array_column($this->offlineSync()->items($this->server()), 'label')))
                ->status(fn () => $this->clashes() ? 'warning' : 'info')
                ->visible(fn () => $this->offlineSync()->hasWaiting($this->server()))
                ->actions(LabeledActions::row([$this->waitingAction()])),
        ];
    }

    private function clashes(): bool
    {
        return in_array(true, array_column($this->offlineSync()->items($this->server()), 'clash'), true);
    }

    private function waitingHeading(): string
    {
        if ($this->clashes()) {
            return 'Changed here and on the server: your choice is needed';
        }
        $n = count($this->offlineSync()->items($this->server()));

        return $n === 1 ? '1 change is waiting for the server' : "{$n} changes are waiting for the server";
    }

    private function waitingAction(): Action
    {
        return Action::make('waitingChanges')
            ->label(fn () => $this->clashes() ? 'Choose' : 'View or cancel')
            ->icon('tabler-list-details')
            ->color('gray')
            ->visible(fn () => $this->canWrite())
            ->modalHeading('Waiting changes')
            ->modalWidth('2xl')
            ->modalSubmitActionLabel('Apply')
            ->schema(function (): array {
                $sections = [];
                foreach ($this->offlineSync()->items($this->server()) as $key => $item) {
                    $lines = array_slice($item['lines'], 0, 25);
                    if (count($item['lines']) > 25) {
                        $lines[] = 'and ' . (count($item['lines']) - 25) . ' more';
                    }
                    $sections[] = Section::make($item['label'])
                        ->description('Saved ' . $this->clock($item['at']))
                        ->schema([
                            ...array_map(fn (string $line) => Text::make($line), $lines),
                            ...($item['error'] ? [Text::make($item['error'])->color('danger')] : []),
                            Radio::make('choice.' . md5($key))
                                ->hiddenLabel()
                                ->options($item['clash']
                                    ? ['mine' => 'Use mine', 'theirs' => "Keep the server's", 'keep' => 'Decide later']
                                    : ['keep' => 'Send when the server is back', 'cancel' => 'Cancel this change'])
                                ->default('keep')
                                ->required(),
                        ]);
                }

                return $sections;
            })
            ->action(function (array $data): void {
                abort_unless($this->canWrite(), 403);
                $server = $this->server();
                foreach ($this->offlineSync()->items($server) as $key => $item) {
                    match ($data['choice'][md5($key)] ?? 'keep') {
                        'cancel' => $this->offlineSync()->cancel($server, $key),
                        'mine' => $item['clash'] ? $this->offlineSync()->prefer($server, $key, 'mine', auth()->id()) : null,
                        'theirs' => $item['clash'] ? $this->offlineSync()->prefer($server, $key, 'theirs', auth()->id()) : null,
                        default => null,
                    };
                }
                $this->sendWaiting();
                $this->afterWaitingChanged();
            });
    }

    /** Fill the page again after waiting changes were sent or cancelled. */
    abstract protected function afterWaitingChanged(): void;

    private function clock(int $at): string
    {
        $time = Carbon::createFromTimestamp($at, auth()->user()?->timezone ?: config('app.timezone'));

        return $time->isToday() ? $time->format('H:i') : $time->format('j M H:i');
    }
}
