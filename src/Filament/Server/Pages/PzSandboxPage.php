<?php

namespace ZomboidConfigManager\Filament\Server\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use Throwable;
use ZomboidConfigManager\Filament\Server\Pages\Concerns\InteractsWithZomboidServer;
use ZomboidConfigManager\Services\Defaults;
use ZomboidConfigManager\Services\ItemCatalog;
use ZomboidConfigManager\Services\PresetStore;
use ZomboidConfigManager\Services\SandboxTypes;
use ZomboidConfigManager\Services\ZomboidLuaSerializer;
use ZomboidConfigManager\Support\IniCodec;
use ZomboidConfigManager\Support\LabeledActions;

/**
 * Sandbox: <save>_SandboxVars.lua. The form only holds the fields on screen; saving lays them over the file
 * as loaded, so settings without a field (and mod settings) are written back unchanged.
 *
 * @property Schema $form
 */
class PzSandboxPage extends Page implements HasForms
{
    use InteractsWithForms;
    use InteractsWithZomboidServer;

    protected string $view = 'zomboid-config-manager::form-page';

    protected static ?string $slug = 'zomboid-sandbox';

    protected static ?int $navigationSort = 53;

    protected static string|BackedEnum|null $navigationIcon = 'tabler-skull';

    public ?array $data = [];

    #[Locked]
    public array $loaded = [];

    #[Locked]
    public array $customTypes = [];

    #[Locked]
    public bool $fromDefaults = false;

    /** A loaded preset, applied under the form on save. */
    #[Locked]
    public array $pending = [];

    /** From <save>.ini, read once per load: starter kit items (SpawnItems) and workshop ids (for the item scan). */
    #[Locked]
    public array $kit = [];

    #[Locked]
    public array $workshop = [];

    public static function getNavigationLabel(): string
    {
        return 'Zomboid Sandbox';
    }

    public function getTitle(): string
    {
        return 'Sandbox';
    }

    public function getSubheading(): ?string
    {
        return $this->save !== '' ? "{$this->save}_SandboxVars.lua · applies to new worlds, and to most settings on the next restart." : null;
    }

    public function mount(): void
    {
        $this->load();
    }

    protected function load(): void
    {
        $this->pending = [];
        if (! $this->resolveSave() || $this->save === '') {
            $this->loaded = [];
            $this->form->fill([]);
            $this->noteCopy();

            return;
        }

        $ini = IniCodec::parse($this->repo()->readIniRaw($this->zServer(), $this->save));
        $this->kit = array_values(array_filter(array_map('trim', explode(',', (string) ($ini['SpawnItems'] ?? ''))), fn ($v) => $v !== ''));
        $this->workshop = array_values(array_filter(array_map('trim', explode(';', (string) ($ini['WorkshopItems'] ?? ''))), fn ($v) => $v !== ''));

        $read = $this->repo()->readSandbox($this->zServer(), $this->save);
        $this->loaded = $read['data'];
        $this->customTypes = $read['customTypes'];
        $this->fromDefaults = $read['fromDefaults'];
        $this->form->fill(['sandbox' => $this->loaded]);
        $this->noteCopy();
    }

    /* ------------------------------------------------------------------ form */

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->disabled(fn () => ! $this->canWrite() || $this->save === '')
            ->components([
                ...$this->offlineCallouts(),
                Callout::make("Can't reach the game server")
                    ->description(fn () => $this->nodeError)
                    ->danger()
                    ->visible(fn () => $this->nodeError !== null),
                Callout::make('No world save yet')
                    ->description('Create one on the Zomboid overview page first.')
                    ->warning()
                    ->visible(fn () => $this->nodeError === null && $this->save === ''),
                Callout::make('This save has no SandboxVars file yet')
                    ->description('Showing the Build 42 defaults. Saving creates the file.')
                    ->info()
                    ->visible(fn () => $this->fromDefaults && $this->save !== ''),
                Callout::make('Preset loaded')
                    ->description('Review the values, then save to write them to the server.')
                    ->info()
                    ->visible(fn () => $this->pending !== []),
                ...($this->save === '' ? [] : ($this->isExpert() ? [$this->expertTabs()] : $this->easySections())),
            ]);
    }

    /** @return array<int, Component> */
    private function easySections(): array
    {
        $schemaFields = Defaults::sandboxFields();
        $sections = [];
        foreach (Defaults::iniFields()['sandbox_easy'] as $title => $keys) {
            $sections[] = Section::make($title)->columns(['default' => 1, 'sm' => 2, 'xl' => 4])->schema(
                array_map(fn ($key) => $this->field($key, $schemaFields[$key] ?? null), $keys)
            );
            if (count($sections) === 1) {
                $sections[] = $this->starterKitSection(withToggle: true);
            }
        }

        if ($mods = $this->modSections()) {
            $sections[] = Section::make('Mod settings')->description('Settings added by mods, read from the file.')->collapsible()->schema($mods);
        }

        return $sections;
    }

    private function expertTabs(): Tabs
    {
        $tabs = [];
        foreach (Defaults::sandboxSchema() as $key => $group) {
            $tabs[] = Tab::make($group['label'])->key($key)->columns(['default' => 1, 'sm' => 2, 'xl' => 4])->schema(array_map(fn ($f) => $this->field($f['key'], $f), $group['fields']));
        }
        if ($mods = $this->modSections()) {
            $tabs[] = Tab::make('Mods')->key('mods')->icon('tabler-puzzle')->schema($mods);
        }
        if ($other = $this->otherVanillaFields()) {
            $tabs[] = Tab::make('Other')->key('other')->icon('tabler-list-details')->columns(['default' => 1, 'sm' => 2, 'xl' => 4])->schema($other);
        }
        $tabs[] = Tab::make('Starter kit')->key('kit')->icon('tabler-backpack')->schema([$this->starterKitSection(withToggle: false)]);

        return Tabs::make('Sandbox')->persistTabInQueryString('tab')->tabs($tabs);
    }

    /** @return array<int, Section> */
    private function modSections(): array
    {
        $out = [];
        foreach (SandboxTypes::modGroups($this->loaded, $this->customTypes) as $key => $group) {
            $out[] = Section::make($group['label'])->key('mod-' . md5($key))->columns(['default' => 1, 'sm' => 2, 'xl' => 4])->collapsible()->collapsed(count($group['fields']) > 12)
                ->schema(array_map(fn ($f) => $this->field($f['key'], ['label' => $f['label'], 'type' => $f['type']]), $group['fields']));
        }

        return $out;
    }

    /** Vanilla scalars with no schema field (only in Expert mode). @return array<int, Component> */
    private function otherVanillaFields(): array
    {
        $schemaKeys = Defaults::sandboxFields();
        $modTop = array_keys(SandboxTypes::modGroups($this->loaded, $this->customTypes));
        $flat = [];
        $walk = function (array $arr, string $prefix = '') use (&$walk, &$flat): void {
            foreach ($arr as $k => $v) {
                $path = $prefix === '' ? (string) $k : "{$prefix}.{$k}";
                is_array($v) ? $walk($v, $path) : $flat[$path] = $v;
            }
        };
        $walk($this->loaded);

        $out = [];
        foreach ($flat as $key => $value) {
            $top = explode('.', $key)[0];
            if ($key === 'VERSION' || isset($schemaKeys[$key]) || in_array($top, $modTop, true)) {
                continue;
            }
            $out[] = $this->field($key, ['label' => SandboxTypes::humanize($key), 'type' => $this->customTypes[$key] ?? SandboxTypes::typeOf($value)]);
        }

        return $out;
    }

    private function field(string $key, ?array $def): Component
    {
        $value = data_get($this->loaded, $key);
        $type = $def['type'] ?? ($this->customTypes[$key] ?? SandboxTypes::typeOf($value));
        $label = $def['label'] ?? SandboxTypes::humanize($key);
        $path = 'sandbox.' . $key;
        $hint = $this->isExpert() ? $key : null;

        return match ($type) {
            'bool' => Toggle::make($path)->label($label)->hint($hint),
            'select' => Select::make($path)->label($label)->hint($hint)->options($def['options'] ?? [])->native(false)->selectablePlaceholder(false),
            'int' => TextInput::make($path)->label($label)->hint($hint)->numeric()->integer(),
            'float' => TextInput::make($path)->label($label)->hint($hint)->numeric()->step($def['step'] ?? 'any'),
            default => TextInput::make($path)->label($label)->hint($hint),
        };
    }

    /** In Expert mode the StarterKit toggle already sits on the Character tab, and one key can only have one field. */
    private function starterKitSection(bool $withToggle): Section
    {
        return Section::make('Starter kit')
            ->icon('tabler-backpack')
            ->description('Items every new character spawns with. The item list lives in the .ini (SpawnItems).'
                . ($withToggle ? '' : ' Turn the kit on with "Spawn With Starter Kit" on the Character tab.'))
            ->schema(array_values(array_filter([
                $withToggle ? Toggle::make('sandbox.StarterKit')->label('Spawn with starter kit') : null,
                Callout::make(fn () => $this->kitSummary())->color('gray')->icon('tabler-package')
                    ->actions([$this->starterKitAction()]),
            ])));
    }

    private function kitSummary(): string
    {
        $items = $this->kitItems();
        if ($items === []) {
            return 'No items in the kit.';
        }
        $counts = array_count_values($items);
        $parts = [];
        foreach (array_slice($counts, 0, 6, true) as $id => $n) {
            $parts[] = ($n > 1 ? "{$n}× " : '') . $id;
        }

        return count($items) . ' ' . str('item')->plural(count($items)) . ': ' . implode(', ', $parts) . (count($counts) > 6 ? ', …' : '');
    }

    /** @return array<int, string> */
    private function kitItems(): array
    {
        return $this->kit;
    }

    private function starterKitAction(): Action
    {
        return Action::make('starterKit')
            ->label('Edit items')
            ->icon('tabler-pencil')
            ->color('gray')
            ->size('sm')
            ->visible(fn () => $this->canWrite() && $this->save !== '')
            ->modalHeading('Starter kit items')
            ->modalDescription(fn () => "Saved to {$this->save}.ini right away. Search finds vanilla items and items from installed mods.")
            ->modalSubmitActionLabel('Save kit')
            ->modalWidth('3xl')
            ->fillForm(function () {
                $rows = [];
                foreach ($this->kitItems() as $id) {
                    $last = array_key_last($rows);
                    if ($last !== null && $rows[$last]['id'] === $id) {
                        $rows[$last]['count']++;
                    } else {
                        $rows[] = ['id' => $id, 'count' => 1];
                    }
                }

                return ['rows' => $rows, 'extra' => []];
            })
            ->extraModalFooterActions([
                Action::make('kitDefaults')->label('Use the default kit')->color('gray')
                    ->action(function () {
                        $this->writeKit(explode(',', Defaults::DEFAULT_STARTER_KIT));
                        Notification::make()->title('Starter kit set to the defaults')->success()->send();
                    })->cancelParentActions(),
                Action::make('kitRefresh')->label('Rescan items')->color('gray')
                    ->action(function () {
                        $n = count(app(ItemCatalog::class)->items($this->zServer(), $this->workshopIds(), true));
                        Notification::make()->title("Found {$n} items")->body('Open the editor again to search them.')->success()->send();
                    })->cancelParentActions(),
            ])
            ->schema([
                Repeater::make('rows')
                    ->hiddenLabel()
                    ->table([
                        Repeater\TableColumn::make('Item'),
                        Repeater\TableColumn::make('Count')->width('7rem'),
                    ])
                    ->compact()
                    ->reorderable()
                    ->addActionLabel('Add item')
                    ->defaultItems(0)
                    ->schema([
                        Select::make('id')
                            ->hiddenLabel()
                            ->required()
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search) => $this->searchItems($search))
                            ->getOptionLabelUsing(fn ($value) => $this->itemLabel((string) $value)),
                        TextInput::make('count')->hiddenLabel()->numeric()->integer()->minValue(1)->maxValue(50)->default(1)->required(),
                    ]),
                TagsInput::make('extra')
                    ->label('Item IDs not in the search')
                    ->placeholder('Module.ItemName, then Enter')
                    ->helperText('For items the scan did not find, e.g. Base.Axe.'),
            ])
            ->action(function (array $data) {
                $items = [];
                foreach ($data['rows'] ?? [] as $row) {
                    $id = trim((string) ($row['id'] ?? ''));
                    for ($i = 0; $id !== '' && $i < max(1, (int) ($row['count'] ?? 1)); $i++) {
                        $items[] = $id;
                    }
                }
                foreach ($data['extra'] ?? [] as $id) {
                    if (preg_match('/^[A-Za-z0-9_]+\.[A-Za-z0-9_.-]+$/', trim((string) $id))) {
                        $items[] = trim((string) $id);
                    }
                }
                $this->writeKit($items);
                Notification::make()->title('Starter kit saved')->body(count($items) . ' items. Turn on "Spawn with starter kit" and save the sandbox if it is off.')->success()->send();
            });
    }

    private function writeKit(array $items): void
    {
        try {
            $items = array_values(array_filter(array_map('trim', $items), fn ($v) => $v !== ''));
            $this->beforeSave();
            $this->repo()->setIniKeys($this->zServer(), $this->save, ['SpawnItems' => implode(',', $items)]);
            $this->reachedServer();
            $this->kit = $items;
        } catch (Throwable $e) {
            $this->notifyError('Starter kit not saved', $e);
        }
    }

    private function workshopIds(): array
    {
        return $this->workshop;
    }

    /** @return array<string, string> */
    private function searchItems(string $search): array
    {
        $q = strtolower(trim($search));
        if ($q === '') {
            return [];
        }
        $out = [];
        foreach (app(ItemCatalog::class)->items($this->zServer(), $this->workshopIds()) as $item) {
            if (str_contains(strtolower($item['id'] . ' ' . $item['name'] . ' ' . $item['source']), $q)) {
                $out[$item['id']] = "{$item['name']} ({$item['id']})" . ($item['source'] !== 'Vanilla' ? " · {$item['source']}" : '');
                if (count($out) >= 50) {
                    break;
                }
            }
        }
        if (preg_match('/^[A-Za-z0-9_]+\.[A-Za-z0-9_.-]+$/', trim($search)) && ! isset($out[trim($search)])) {
            $out[trim($search)] = trim($search) . ' (as typed)';
        }

        return $out;
    }

    private function itemLabel(string $id): string
    {
        foreach (app(ItemCatalog::class)->items($this->zServer(), $this->workshopIds()) as $item) {
            if ($item['id'] === $id) {
                return "{$item['name']} ({$id})";
            }
        }

        return $id;
    }

    /* ------------------------------------------------------------------ saving */

    private function edited(array $state): array
    {
        return array_replace_recursive($this->loaded, $this->pending, (array) ($state['sandbox'] ?? []));
    }

    public function save(bool $restart = false): void
    {
        abort_unless($this->canWrite() && $this->save !== '', 403);
        $this->beforeSave();

        try {
            $this->repo()->writeSandbox($this->zServer(), $this->save, $this->edited($this->form->getState()), $this->customTypes);
        } catch (Throwable $e) {
            $this->notifyError('Not saved', $e);

            return;
        }

        $this->notifySaved("{$this->save}_SandboxVars.lua", $restart);
        $this->load();
    }

    protected function getHeaderActions(): array
    {
        return LabeledActions::header([
            Action::make('save')
                ->label(fn () => $this->saveLabel())
                ->icon('tabler-device-floppy')
                ->keyBindings(['mod+s'])
                ->visible(fn () => $this->canWrite() && $this->save !== '')
                ->action(fn () => $this->save()),
            Action::make('saveRestart')
                ->label('Save and restart')
                ->icon('tabler-reload')
                ->color('gray')
                ->visible(fn () => ! $this->isOffline() && $this->canWrite() && $this->canRestart() && $this->save !== '')
                ->requiresConfirmation()
                ->modalDescription('Players are disconnected while the server restarts.')
                ->action(fn () => $this->save(restart: true)),
            $this->switchSaveAction(),
            ActionGroup::make([
                $this->modeAction(),
                $this->loadPresetAction(),
                $this->savePresetAction(),
                $this->deletePresetAction(),
                $this->rawAction(),
                Action::make('reload')
                    ->label('Reload from server')
                    ->icon('tabler-refresh')
                    ->tooltip('Read the file again and discard unsaved changes')
                    ->action(fn () => $this->reloadFromServer()),
            ])->label('More')->icon('tabler-dots-vertical')->color('gray')->button(),
        ]);
    }

    /* ------------------------------------------------------------------ presets & raw */

    private function presets(): PresetStore
    {
        return app(PresetStore::class);
    }

    private function loadPresetAction(): Action
    {
        return Action::make('loadPreset')
            ->label('Load a preset')
            ->icon('tabler-file-import')
            ->visible(fn () => $this->canWrite() && $this->save !== '')
            ->modalHeading('Load sandbox settings')
            ->modalDescription('Fills the form; nothing is written until you save.')
            ->modalSubmitActionLabel('Load')
            ->modalWidth('md')
            ->schema([
                Select::make('preset')->label('Preset')->required()->native(false)
                    ->options(function () {
                        $opts = ['Built in' => collect(PresetStore::BUILTIN_SANDBOX)->mapWithKeys(fn ($l, $k) => ["builtin:{$k}" => $l])->all()];
                        if ($custom = $this->presets()->listSandbox($this->zServer())) {
                            $opts['Saved on this server'] = collect($custom)->mapWithKeys(fn ($p) => ["custom:{$p}" => $p])->all();
                        }

                        return $opts;
                    }),
            ])
            ->action(function (array $data) {
                [$kind, $ref] = array_pad(explode(':', (string) $data['preset'], 2), 2, '');
                $preset = $kind === 'custom'
                    ? $this->presets()->loadSandbox($this->zServer(), $ref)
                    : $this->presets()->applySandboxPreset($this->edited($this->form->getRawState()), $ref);
                if ($preset === []) {
                    Notification::make()->title('That preset is empty or could not be read')->danger()->send();

                    return;
                }
                $this->pending = $preset;
                $this->form->fill(['sandbox' => array_replace_recursive($this->loaded, $preset)]);
                Notification::make()->title('Preset loaded')->body('Review the values, then save.')->info()->send();
            });
    }

    private function savePresetAction(): Action
    {
        return Action::make('savePreset')
            ->label('Save as preset')
            ->icon('tabler-bookmark-plus')
            ->visible(fn () => ! $this->isOffline() && $this->canWrite() && $this->save !== '')
            ->modalHeading('Save these sandbox settings as a preset')
            ->modalDescription('Stored in "Sandbox Presets" on this server.')
            ->modalWidth('md')
            ->schema([TextInput::make('name')->label('Preset name')->required()->maxLength(64)])
            ->action(function (array $data) {
                try {
                    $name = $this->presets()->saveSandbox($this->zServer(), $data['name'], $this->edited($this->form->getState()), $this->customTypes);
                } catch (Throwable $e) {
                    $this->notifyError('Preset not saved', $e);

                    return;
                }
                Notification::make()->title("Saved preset \"{$name}\"")->success()->send();
            });
    }

    private function deletePresetAction(): Action
    {
        return Action::make('deletePreset')
            ->label('Delete a preset')
            ->icon('tabler-bookmark-minus')
            ->color('danger')
            ->visible(fn () => ! $this->isOffline() && $this->can(['file.delete']) && $this->save !== '')
            ->modalHeading('Delete a preset')
            ->modalWidth('md')
            ->schema([
                Select::make('name')->label('Preset')->required()->native(false)
                    ->options(fn () => collect($this->presets()->listSandbox($this->zServer()))->mapWithKeys(fn ($p) => [$p => $p])->all()),
            ])
            ->action(function (array $data) {
                try {
                    $this->presets()->deleteSandbox($this->zServer(), $data['name']);
                } catch (Throwable $e) {
                    $this->notifyError('Preset not deleted', $e);

                    return;
                }
                Notification::make()->title("Deleted preset \"{$data['name']}\"")->success()->send();
            });
    }

    private function rawAction(): Action
    {
        return Action::make('raw')
            ->label('Edit the raw file')
            ->icon('tabler-code')
            ->visible(fn () => ! $this->isOffline() && $this->isExpert() && $this->canWrite() && $this->save !== '')
            ->modalHeading(fn () => "{$this->save}_SandboxVars.lua")
            ->modalDescription('Saving here writes the file (types are checked) and replaces any unsaved changes in the form.')
            ->modalSubmitActionLabel('Write file')
            ->modalWidth('5xl')
            ->fillForm(fn () => ['raw' => app(ZomboidLuaSerializer::class)->serializeSandboxVars(SandboxTypes::normalize($this->loaded, $this->customTypes))])
            ->schema([CodeEditor::make('raw')->hiddenLabel()->required()])
            ->action(function (array $data) {
                try {
                    $this->repo()->writeSandboxRaw($this->zServer(), $this->save, (string) $data['raw']);
                } catch (Throwable $e) {
                    $this->notifyError('Not saved', $e);

                    return;
                }
                $this->notifySaved("{$this->save}_SandboxVars.lua", false);
                $this->load();
            });
    }
}
