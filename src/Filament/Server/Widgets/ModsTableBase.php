<?php

namespace ZomboidConfigManager\Filament\Server\Widgets;

use App\Models\Server;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Notifications\Notification;
use Filament\Widgets\TableWidget;
use Livewire\Attributes\On;
use Throwable;
use ZomboidConfigManager\Filament\Server\Pages\Concerns\InteractsWithZomboidServer;
use ZomboidConfigManager\Support\Access;
use ZomboidConfigManager\Support\LabeledActions;
use ZomboidConfigManager\Support\ServerFiles;
use ZomboidConfigManager\Workshop\ModList;
use ZomboidConfigManager\Workshop\SteamWorkshop;
use ZomboidConfigManager\Workshop\WorldMods;

/**
 * Shared by the three tables of the Zomboid Mods page (Find → Test → On the server). They all read and write
 * the same .zomboid-workshop.json; every write dispatches "zcm-mods-updated" so the others and the page's
 * badges refresh. Ported from "Zomboid Workshop Mods" by Tevo (MIT), with this plugin's permission checks:
 * every write is hidden without file.create + file.update AND refused on the server side.
 */
abstract class ModsTableBase extends TableWidget
{
    use InteractsWithZomboidServer;

    protected int|string|array $columnSpan = 'full';

    /** @var array{mods: array<int, array<string, mixed>>, extra_mod_ids: array<int, string>, homologation: array<string, mixed>, last_apply: ?array}|null */
    protected ?array $data = null;

    public static function canView(): bool
    {
        return static::canAccess();
    }

    protected static function t(string $key, array $replace = []): string
    {
        return trans('zomboid-config-manager::workshop.' . $key, $replace);
    }

    protected function modList(): ModList
    {
        return app(ModList::class);
    }

    protected function steam(): SteamWorkshop
    {
        return app(SteamWorkshop::class);
    }

    /** Refuses the current request unless the user may change files on this server. */
    protected function guardWrite(): void
    {
        abort_unless($this->canWrite(), 403);
    }

    /** Mods of this row that the world already has baked in. null = the world could not be read (not "none"). */
    protected function worldModsFor(array $record): ?array
    {
        return app(WorldMods::class)->entryModsInWorld($this->server(), $this->save, $record);
    }

    /** Set when the mod list could not be read: the tables show it and refuse every change. */
    protected ?string $readError = null;

    protected function getData(): array
    {
        if ($this->data === null) {
            try {
                $this->data = $this->modList()->load($this->server());
                $this->readError = null;
            } catch (Throwable $e) {
                $this->readError = 'The mod list could not be read from the game server, so nothing can be changed right now. ' . $e->getMessage();
                $this->data = ['mods' => [], 'extra_mod_ids' => [], 'homologation' => [], 'last_apply' => null, 'unreadable' => true];
            }
        }

        return $this->data;
    }

    /** Writes need a readable list: saving after a failed read would replace the real one. */
    protected function canWrite(): bool
    {
        return $this->can(['file.create', 'file.update']) && empty($this->getData()['unreadable']);
    }

    protected function saveData(array $data): void
    {
        $this->guardWrite();
        $data['mods'] = array_values($data['mods']);
        $this->modList()->save($this->server(), $data);
        $this->reachedServer(quiet: true);
        $this->data = $data;
        $this->dispatch('zcm-mods-updated');
    }

    #[On('zcm-mods-updated')]
    public function refreshModList(): void
    {
        $this->data = null;
    }

    protected static function isCandidate(array $entry): bool
    {
        return ($entry['status'] ?? null) === 'candidate';
    }

    protected function candidates(): array
    {
        return array_values(array_filter($this->getData()['mods'], fn ($e) => static::isCandidate($e)));
    }

    protected function activeMods(): array
    {
        return array_values(array_filter($this->getData()['mods'], fn ($e) => ! static::isCandidate($e)));
    }

    protected function findIndex(string $workshopId): ?int
    {
        foreach ($this->getData()['mods'] as $index => $entry) {
            if ((string) $entry['workshop_id'] === $workshopId) {
                return $index;
            }
        }

        return null;
    }

    protected static function compactNumber(int $number): string
    {
        return match (true) {
            $number >= 1_000_000 => rtrim(rtrim(number_format($number / 1_000_000, 1), '0'), '.') . 'M',
            $number >= 1_000 => rtrim(rtrim(number_format($number / 1_000, 1), '0'), '.') . 'k',
            default => (string) $number,
        };
    }

    protected static function workshopUrl(array $record): string
    {
        return 'https://steamcommunity.com/sharedfiles/filedetails/?id=' . rawurlencode((string) $record['workshop_id']);
    }

    /* ------------------------------------------------------------------ test (staging) server */

    /** The configured test server, when it is a Zomboid server this user may change files on. */
    protected function hmlServer(): ?Server
    {
        $id = $this->getData()['homologation']['hml_server_id'] ?? null;
        if (! $id || (int) $id === (int) $this->server()->id) {
            return null;
        }
        $server = Server::find($id);
        if (! $server || ! Access::isZomboidServer($server) || ! Access::allows($server, auth()->user(), ['file.create', 'file.update'])) {
            return null;
        }

        return $server;
    }

    protected function hmlServerOptions(): array
    {
        return Server::query()->whereKeyNot($this->server()->id)->get()
            ->filter(fn (Server $s) => Access::isZomboidServer($s) && Access::allows($s, auth()->user(), ['file.create', 'file.update']))
            ->mapWithKeys(fn (Server $s) => [$s->id => $s->name])
            ->all();
    }

    protected function configureHmlAction(string $name): Action
    {
        return Action::make($name)
            ->label(static::t('actions.configure_hml'))
            ->icon('tabler-flask-2')
            ->color('gray')
            ->visible(fn () => $this->canWrite())
            ->schema([
                Select::make('hml_server_id')
                    ->label(static::t('forms.hml_server_label'))
                    ->helperText(static::t('forms.hml_server_help'))
                    ->options(fn () => $this->hmlServerOptions())
                    ->placeholder('—'),
            ])
            ->fillForm(fn () => ['hml_server_id' => $this->getData()['homologation']['hml_server_id'] ?? null])
            ->action(function (array $data) {
                $this->guardWrite();
                $id = $data['hml_server_id'] ? (int) $data['hml_server_id'] : null;
                abort_unless($id === null || array_key_exists($id, $this->hmlServerOptions()), 403);
                $list = $this->getData();
                $list['homologation']['hml_server_id'] = $id;
                $this->saveData($list);
                Notification::make()->title(static::t($id ? 'notifications.hml_saved' : 'notifications.hml_cleared'))->success()->send();
            });
    }

    /* ------------------------------------------------------------------ list changes */

    /** Adds a Workshop item to the test queue, with its details and the mod ids found for it. */
    protected function addWorkshopItem(array $item, bool $notify = true): void
    {
        $this->guardWrite();
        $workshopId = (string) $item['workshop_id'];
        if (! ctype_digit($workshopId)) {
            return;
        }
        if ($this->findIndex($workshopId) !== null) {
            if ($notify) {
                Notification::make()->title(static::t('notifications.already_in_list'))->info()->send();
            }

            return;
        }

        if (! isset($item['description'], $item['title'])) {
            $details = $this->steam()->details([$workshopId]);
            $item = array_merge($details[$workshopId] ?? ['workshop_id' => $workshopId, 'title' => "Item {$workshopId}"], $item);
        }
        $modIds = SteamWorkshop::extractModIds((string) ($item['description'] ?? ''));
        $diskIds = $this->modList()->scanModIdsOnDisk($this->server(), $workshopId);
        if ($diskIds !== []) {
            $modIds = array_values(array_unique(array_merge($diskIds, $modIds)));
        }

        $entry = [
            'workshop_id' => $workshopId,
            'title' => (string) ($item['title'] ?? "Item {$workshopId}"),
            'preview_url' => $item['preview_url'] ?? null,
            'mod_ids' => $modIds,
            'selected_mod_ids' => $modIds,
            'enabled' => true,
            'status' => 'candidate',
        ];
        $data = $this->getData();
        $data['mods'][] = $entry;
        $this->saveData($data);

        if ($notify) {
            $modIds !== []
                ? Notification::make()->title(static::t('notifications.added_candidate'))->body(static::t('notifications.added_candidate_body', ['title' => $entry['title']]))->success()->send()
                : Notification::make()->title(static::t('notifications.added_no_ids'))->body(static::t('notifications.added_no_ids_body', ['rescan' => static::t('row.rescan')]))->warning()->send();
        }
    }

    protected function move(string $workshopId, int $delta): void
    {
        $data = $this->getData();
        $index = $this->findIndex($workshopId);
        if ($index === null) {
            return;
        }
        // Swap with the nearest neighbour of the same section (queue and active entries share one array).
        $isCandidate = static::isCandidate($data['mods'][$index]);
        $target = $index + $delta;
        while ($target >= 0 && $target < count($data['mods']) && static::isCandidate($data['mods'][$target]) !== $isCandidate) {
            $target += $delta;
        }
        if ($target < 0 || $target >= count($data['mods'])) {
            return;
        }
        [$data['mods'][$index], $data['mods'][$target]] = [$data['mods'][$target], $data['mods'][$index]];
        $this->saveData($data);
    }

    /* ------------------------------------------------------------------ shared row actions */

    /** Everything a row can do besides its main button, as a menu of labelled items. */
    protected function moreMenu(array $actions): ActionGroup
    {
        return LabeledActions::menu(ActionGroup::make($actions)->label('More')->color('gray'));
    }

    protected function moveUpAction(): Action
    {
        return Action::make('move_up')
            ->iconButton()
            ->color('gray')
            ->label(static::t('row.move_up'))
            ->icon('tabler-arrow-up')
            ->tooltip(static::t('row.move_up'))
            ->visible(fn () => $this->canWrite())
            ->disabled(fn (array $record) => ($record['position'] ?? 0) === 0)
            ->action(fn (array $record) => $this->move((string) $record['workshop_id'], -1));
    }

    protected function moveDownAction(bool $candidates): Action
    {
        return Action::make('move_down')
            ->iconButton()
            ->color('gray')
            ->label(static::t('row.move_down'))
            ->icon('tabler-arrow-down')
            ->tooltip(static::t('row.move_down'))
            ->visible(fn () => $this->canWrite())
            ->disabled(fn (array $record) => ($record['position'] ?? 0) >= ($candidates ? count($this->candidates()) : count($this->activeMods())) - 1)
            ->action(fn (array $record) => $this->move((string) $record['workshop_id'], 1));
    }

    protected function editIdsAction(): Action
    {
        return Action::make('edit_mod_ids')
            ->label(static::t('row.edit_ids'))
            ->icon('tabler-edit')
            ->tooltip(static::t('row.edit_ids'))
            ->visible(fn () => $this->canWrite())
            ->schema(fn (array $record) => [
                CheckboxList::make('selected')
                    ->label(static::t('forms.selected_label'))
                    ->options(array_combine($record['mod_ids'] ?? [], $record['mod_ids'] ?? []) ?: [])
                    ->default($record['selected_mod_ids'] ?? []),
                TagsInput::make('manual')
                    ->label(static::t('forms.manual_label'))
                    ->placeholder(static::t('forms.manual_placeholder')),
            ])
            ->action(function (array $data, array $record) {
                $this->guardWrite();
                $list = $this->getData();
                $index = $this->findIndex((string) $record['workshop_id']);
                if ($index === null) {
                    return;
                }
                $manual = array_values(array_filter(array_map(fn ($id) => trim((string) $id), $data['manual'] ?? []), fn ($id) => $id !== '' && ! str_contains($id, ';') && strlen($id) <= 100));
                $known = $list['mods'][$index]['mod_ids'] ?? [];
                $picked = array_values(array_intersect(array_map('strval', $data['selected'] ?? []), $known));
                $list['mods'][$index]['mod_ids'] = array_values(array_unique(array_merge($known, $manual)));
                $list['mods'][$index]['selected_mod_ids'] = array_values(array_unique(array_merge($picked, $manual)));
                $this->saveData($list);
                Notification::make()->title(static::t('notifications.ids_updated'))->success()->send();
            });
    }

    protected function rescanAction(): Action
    {
        return Action::make('rescan')
            ->label(static::t('row.rescan_short'))
            ->icon('tabler-refresh')
            ->tooltip(static::t('row.rescan'))
            ->visible(fn () => $this->canWrite() && ! $this->isOffline())
            ->action(function (array $record) {
                $this->guardWrite();
                $diskIds = $this->modList()->scanModIdsOnDisk($this->server(), (string) $record['workshop_id']);
                if ($diskIds === []) {
                    Notification::make()->title(static::t('notifications.rescan_empty'))->body(static::t('notifications.rescan_empty_body'))->warning()->send();

                    return;
                }
                $data = $this->getData();
                $index = $this->findIndex((string) $record['workshop_id']);
                if ($index === null) {
                    return;
                }
                $data['mods'][$index]['mod_ids'] = $diskIds;
                if (empty($data['mods'][$index]['selected_mod_ids'])) {
                    $data['mods'][$index]['selected_mod_ids'] = $diskIds;
                }
                $this->saveData($data);
                Notification::make()->title(static::t('notifications.rescan_found', ['ids' => implode(', ', $diskIds)]))->success()->send();
            });
    }

    protected function removeAction(): Action
    {
        return Action::make('remove')
            ->label(static::t('row.remove'))
            ->icon('tabler-trash')
            ->color('danger')
            ->tooltip(static::t('row.remove'))
            ->visible(fn () => $this->canWrite() && ! $this->isOffline())
            ->requiresConfirmation()
            ->modalIcon(fn (array $record) => $this->worldModsFor($record) ? 'tabler-alert-triangle' : null)
            ->modalHeading(fn (array $record) => static::t($this->worldModsFor($record) ? 'modals.remove_heading_danger' : 'modals.remove_heading'))
            ->modalDescription(function (array $record) {
                $inWorld = $this->worldModsFor($record);

                return $inWorld
                    ? static::t('modals.remove_description_danger', ['title' => $record['title'], 'mods' => implode(', ', $inWorld)])
                    : static::t('modals.remove_description', ['title' => $record['title']]);
            })
            ->action(function (array $record) {
                $this->guardWrite();
                $data = $this->getData();
                $index = $this->findIndex((string) $record['workshop_id']);
                if ($index === null) {
                    return;
                }
                unset($data['mods'][$index]);
                $this->saveData($data);
                $workshopId = (string) $record['workshop_id'];
                // Files of an item the server's config still loads stay until "Save to server" takes it out.
                if (! $this->modList()->safeToDeleteFiles($this->server(), $this->save, $workshopId)) {
                    Notification::make()->title('Removed from the list')->body('Its downloaded files were kept because the server config still loads this mod. Press "Save to server" so the server stops loading it.')->success()->send();

                    return;
                }
                $wiped = $this->deleteModFiles($this->server(), $workshopId);
                Notification::make()->title(static::t($wiped ? 'notifications.removed' : 'notifications.removed_files_kept'))->status($wiped ? 'success' : 'warning')->send();
            });
    }

    /** Deletes a downloaded item from a server's volume. Needs file.delete there; false when it was not done. */
    protected function deleteModFiles(Server $server, string $workshopId): bool
    {
        if (! ctype_digit($workshopId) || ! Access::allows($server, auth()->user(), ['file.delete'])) {
            return false;
        }
        try {
            app(ServerFiles::class)->delete($server, 'steamapps/workshop/content/' . SteamWorkshop::PZ_APP_ID, [$workshopId]);

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    protected static function filterBySearch(array $mods, ?string $search): array
    {
        if (blank($search)) {
            return $mods;
        }
        $needle = strtolower($search);

        return array_values(array_filter($mods, fn (array $e) => str_contains(strtolower($e['title'] ?? ''), $needle)
            || str_contains(strtolower(implode(' ', $e['mod_ids'] ?? [])), $needle)
            || str_contains((string) $e['workshop_id'], $needle)));
    }
}
