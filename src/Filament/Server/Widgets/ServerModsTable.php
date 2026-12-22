<?php

namespace ZomboidConfigManager\Filament\Server\Widgets;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Throwable;
use ZomboidConfigManager\Support\LabeledActions;
use ZomboidConfigManager\Updates\RestartFlow;
use ZomboidConfigManager\Updates\UpdateState;
use ZomboidConfigManager\Workshop\WorldMods;

/**
 * Tab 3: the list that counts on the server. Reorder, switch off, remove, save to the chosen save's ini,
 * and update mods. Ported from Tevo's plugin (MIT), plus the update badge and "Update mods now".
 */
class ServerModsTable extends ModsTableBase
{
    /** @var array<int, string>|null|false false = not asked yet */
    protected array|null|false $worldVictims = false;

    /** Mods the world has that this "Save to server" would stop loading. null = the world could not be read. */
    protected function worldVictims(): ?array
    {
        if ($this->worldVictims === false) {
            $this->worldVictims = app(WorldMods::class)->victims($this->server(), $this->save, $this->getData());
        }

        return $this->worldVictims;
    }

    /** Mods of the world that switching this row off would take out (empty when switching on). */
    protected function disablingHurtsWorld(array $record): array
    {
        return empty($record['enabled']) ? [] : ($this->worldModsFor($record) ?? []);
    }

    /** Switching this row off while nobody can tell whether the world uses it. */
    protected function disablingUnchecked(array $record): bool
    {
        return ! empty($record['enabled']) && $this->isOffline() && $this->worldModsFor($record) === null;
    }

    /** @return array<string, array{acf: int, steam: int}> outdated items from the last update check */
    protected function outdated(): array
    {
        $out = [];
        foreach (app(UpdateState::class)->read($this->server())['last_check']['mods'] ?? [] as $mod) {
            $out[(string) $mod['id']] = $mod;
        }

        return $out;
    }

    public function table(Table $table): Table
    {
        $extras = count($this->getData()['extra_mod_ids']);
        $extrasNote = $extras > 0 ? ' · ' . static::t('badges.loose') . ': ' . $extras : '';
        $savingTo = $this->save !== '' ? " Saving writes to the save \"{$this->save}\"." : '';

        $this->getData();

        return $table
            ->heading('3 · ' . static::t('sections.deployed'))
            ->description(fn () => $this->readError ?? (static::t('sections.deployed_desc') . $extrasNote . $savingTo))
            ->records(function (?string $search) {
                $mods = static::filterBySearch($this->activeMods(), $search);
                $world = app(WorldMods::class);
                $outdated = $this->outdated();
                foreach ($mods as $index => $entry) {
                    $mods[$index]['position'] = $index;
                    // Unknown world collapses to "no badge": the column only warns, it never reassures.
                    $mods[$index]['world_mods'] = $world->entryModsInWorld($this->server(), $this->save, $entry) ?? [];
                    $mods[$index]['update'] = isset($outdated[(string) $entry['workshop_id']]) ? 'Update available' : null;
                }

                return $mods;
            })
            ->paginated([20])
            ->stackedOnMobile()
            ->columns([
                ImageColumn::make('preview_url')->label(''),
                TextColumn::make('title')
                    ->label(static::t('columns.mod'))
                    ->searchable()
                    ->weight('semibold')
                    ->wrap()
                    ->description(fn (array $record): string => static::t('columns.workshop', ['id' => $record['workshop_id']])),
                TextColumn::make('selected_mod_ids')->label(static::t('columns.mod_ids'))->badge()->color('gray')->wrap()->placeholder(static::t('columns.none_detected')),
                TextColumn::make('update')->label('Update')->badge()->color('warning')->icon('tabler-download')->placeholder('—')
                    // Only shown when there is something to say: an empty heading on every card is noise on a phone.
                    ->visible(fn () => $this->outdated() !== []),
                TextColumn::make('world_mods')
                    ->label(static::t('columns.in_world'))
                    ->badge()
                    ->color('danger')
                    ->icon('tabler-alert-triangle')
                    ->tooltip(fn (array $record) => empty($record['world_mods']) ? null : static::t('columns.in_world_tooltip'))
                    ->placeholder('—')
                    ->visible(fn () => (bool) app(WorldMods::class)->worldModIds($this->server(), $this->save)),
                IconColumn::make('enabled')->label(static::t('columns.active'))->boolean(),
            ])
            ->recordUrl(fn (array $record) => static::workshopUrl($record), true)
            ->recordActions([
                ...LabeledActions::row([Action::make('toggle')
                    ->label(fn (array $record) => empty($record['enabled']) ? static::t('row.enable') : static::t('row.disable'))
                    ->icon(fn (array $record) => empty($record['enabled']) ? 'tabler-toggle-left' : 'tabler-toggle-right')
                    ->color('gray')
                    ->visible(fn () => $this->canWrite())
                    // Confirm only when it hurts: switching off a mod the world uses.
                    ->requiresConfirmation(fn (array $record) => $this->disablingHurtsWorld($record) || $this->disablingUnchecked($record))
                    ->modalHidden(fn (array $record) => ! $this->disablingHurtsWorld($record) && ! $this->disablingUnchecked($record))
                    ->modalIcon('tabler-alert-triangle')
                    ->modalIconColor('danger')
                    ->modalSubmitAction(fn ($action) => $action->color('danger'))
                    ->modalHeading(fn (array $record) => $this->disablingUnchecked($record) ? 'Disable this mod?' : static::t('modals.disable_heading_danger'))
                    ->modalDescription(fn (array $record) => $this->disablingUnchecked($record) ? "The server is offline, so the panel can't check whether the current world uses \"{$record['title']}\". If it does, switching the mod off takes it out of the world for every player." : static::t('modals.disable_description_danger', ['title' => $record['title'], 'mods' => implode(', ', $this->disablingHurtsWorld($record))]))
                    ->modalSubmitActionLabel(fn (array $record) => $this->disablingUnchecked($record) ? 'Disable' : static::t('modals.disable_submit_danger'))
                    ->action(function (array $record) {
                        $this->guardWrite();
                        $data = $this->getData();
                        $index = $this->findIndex((string) $record['workshop_id']);
                        if ($index === null) {
                            return;
                        }
                        $data['mods'][$index]['enabled'] = empty($data['mods'][$index]['enabled']);
                        $this->saveData($data);
                    })]),
                $this->moveUpAction(),
                $this->moveDownAction(false),
                $this->moreMenu([$this->editIdsAction(), $this->rescanAction(), $this->removeAction()]),
            ])
            ->headerActions(LabeledActions::row([
                Action::make('update_mods_now')
                    ->label(fn () => ($n = count($this->outdated())) > 0 ? "Update mods now ({$n})" : 'Update mods now')
                    ->icon('tabler-download')
                    ->color(fn () => $this->outdated() ? 'warning' : 'gray')
                    ->visible(fn () => $this->canRestart() && ! $this->isOffline())
                    ->requiresConfirmation()
                    ->modalHeading('Update mods now?')
                    ->modalDescription(fn () => 'Players get a ' . app(UpdateState::class)->read($this->server())['settings']['warn_minutes'] . '-minute warning in game, then the server saves and restarts so Steam downloads the new versions. If nobody is online it restarts straight away.')
                    ->modalSubmitActionLabel('Warn players and restart')
                    ->action(function () {
                        abort_unless($this->canRestart(), 403);
                        try {
                            $message = app(RestartFlow::class)->updateModsNow($this->server(), (string) (auth()->user()?->username ?? 'panel user'));
                            Notification::make()->title('Mod update')->body($message)->success()->send();
                        } catch (Throwable $e) {
                            report($e);
                            Notification::make()->title('Mods were not updated')->body($e instanceof \RuntimeException ? $e->getMessage() : 'Something went wrong; nothing was restarted.')->danger()->send();
                        }
                    }),
                Action::make('import_ini')
                    ->label(static::t('actions.import_ini'))
                    ->icon('tabler-file-import')
                    ->color('gray')
                    ->visible(fn () => $this->canWrite() && ! $this->isOffline())
                    ->requiresConfirmation()
                    ->modalHeading(static::t('modals.import_ini_heading'))
                    ->modalDescription(static::t('modals.import_ini_description'))
                    ->action(fn () => $this->importFromIni()),
                Action::make('apply')
                    ->label(fn () => $this->isOffline() ? 'Save and sync later' : static::t('actions.apply'))
                    ->icon('tabler-device-floppy')
                    ->color('primary')
                    ->visible(fn () => $this->canWrite())
                    ->requiresConfirmation()
                    // Saving is where Mods= changes, so this is where the world check lives.
                    ->modalIcon(fn () => $this->worldVictims() ? 'tabler-alert-triangle' : null)
                    ->modalIconColor(fn () => $this->worldVictims() ? 'danger' : null)
                    ->modalSubmitAction(fn ($action) => $this->worldVictims() ? $action->color('danger') : $action)
                    ->modalHeading(fn () => static::t($this->worldVictims() ? 'modals.apply_heading_danger' : 'modals.apply_heading'))
                    ->modalSubmitActionLabel(fn () => $this->worldVictims() ? static::t('modals.apply_submit_danger') : null)
                    ->modalDescription(function () {
                        if ($victims = $this->worldVictims()) {
                            return static::t('modals.apply_description_danger', ['count' => count($victims), 'mods' => implode(', ', $victims)]);
                        }
                        $data = $this->getData();
                        $enabled = count(array_filter($data['mods'], fn ($e) => ! empty($e['enabled']) && ! static::isCandidate($e)));

                        return static::t('modals.apply_description', ['enabled' => $enabled, 'total' => count($data['mods'])]) . " Save: \"{$this->save}\"."
                            . ($this->isOffline() ? ' The server is offline, so the panel can\'t check whether the current world still uses a mod you switched off.' : '');
                    })
                    ->action(fn () => $this->applyToServer()),
                Action::make('undo_apply')
                    ->label(static::t('actions.undo_apply'))
                    ->icon('tabler-arrow-back-up')
                    ->color('gray')
                    ->visible(fn () => $this->canWrite() && ! $this->isOffline() && $this->modList()->canUndoApply($this->server(), $this->getData()))
                    ->requiresConfirmation()
                    ->modalHeading(static::t('modals.undo_heading'))
                    ->modalDescription(static::t('modals.undo_description'))
                    ->action(function () {
                        $this->guardWrite();
                        try {
                            $result = $this->modList()->undoApply($this->server(), $this->save, $this->getData());
                            $this->afterIniChange();
                            Notification::make()->title(static::t('notifications.undone'))->body(static::t('notifications.undone_body', ['workshop' => count($result['workshop_ids']), 'ids' => count($result['mod_ids'])]))->success()->persistent()->send();
                        } catch (Throwable $e) {
                            report($e);
                            Notification::make()->title(static::t('notifications.undo_failed'))->body($e instanceof \RuntimeException ? $e->getMessage() : 'The game server node did not accept the change.')->danger()->send();
                        }
                    }),
                Action::make('restart')
                    ->label(static::t('actions.restart'))
                    ->icon('tabler-refresh-alert')
                    ->color('danger')
                    ->visible(fn () => $this->canRestart() && ! $this->isOffline())
                    ->requiresConfirmation()
                    ->modalHeading(static::t('modals.restart_heading'))
                    ->modalDescription(static::t('modals.restart_description'))
                    ->action(function () {
                        abort_unless($this->canRestart(), 403);
                        $error = $this->restartServer();
                        $error === null
                            ? Notification::make()->title(static::t('notifications.restart_sent'))->success()->send()
                            : Notification::make()->title(static::t('notifications.restart_failed'))->body($error)->danger()->send();
                    }),
            ]));
    }

    /** "Save to server": writes Mods= and WorkshopItems= of the chosen save. */
    protected function applyToServer(): void
    {
        $this->guardWrite();
        if ($this->save === '') {
            Notification::make()->title(static::t('notifications.apply_failed'))->body('No world save is selected.')->danger()->send();

            return;
        }
        try {
            $result = $this->modList()->applyToIni($this->server(), $this->save, $this->getData());
            $this->afterIniChange();
            if (! $this->reachedServer()) {
                return;
            }
            Notification::make()->title(static::t('notifications.applied'))->body(static::t('notifications.applied_body', ['workshop' => count($result['workshop_ids']), 'ids' => count($result['mod_ids'])]))->success()->persistent()->send();
        } catch (Throwable $e) {
            report($e);
            Notification::make()->title(static::t('notifications.apply_failed'))->body($e instanceof \RuntimeException ? $e->getMessage() : 'The game server node did not accept the change.')->danger()->send();
        }
    }

    protected function afterIniChange(): void
    {
        $this->data = null;
        $this->worldVictims = false;
        $this->dispatch('zcm-mods-updated');
    }

    /** "Import current setup": brings the list in line with what the chosen save's ini runs. */
    protected function importFromIni(): void
    {
        $this->guardWrite();
        try {
            $result = $this->modList()->importCurrent($this->server(), $this->save, $this->getData());
            if ($result['imported'] === 0) {
                Notification::make()->title(static::t('notifications.ini_no_items'))->warning()->send();

                return;
            }
            $this->saveData($result['data']);
            $extraNote = $result['extras'] === [] ? '' : static::t('notifications.ini_imported_extras', ['count' => count($result['extras'])]);
            $offNote = $result['disabled'] === 0 ? '' : static::t('notifications.ini_imported_disabled', ['count' => $result['disabled']]);
            Notification::make()->title(static::t('notifications.ini_imported', ['count' => $result['imported']]) . $extraNote . $offNote)->success()->send();
        } catch (Throwable $e) {
            report($e);
            Notification::make()->title('Could not import')->body($e instanceof \RuntimeException ? $e->getMessage() : static::t('notifications.steam_error_body'))->danger()->send();
        }
    }
}
