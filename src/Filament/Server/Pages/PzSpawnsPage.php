<?php

namespace ZomboidConfigManager\Filament\Server\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ViewField;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Throwable;
use ZomboidConfigManager\Filament\Server\Pages\Concerns\InteractsWithZomboidServer;
use ZomboidConfigManager\Services\Defaults;
use ZomboidConfigManager\Services\SpawnService;
use ZomboidConfigManager\Services\ZomboidLuaSerializer;
use ZomboidConfigManager\Support\IniCodec;
use ZomboidConfigManager\Support\LabeledActions;
use ZomboidConfigManager\Support\Names;
use ZomboidConfigManager\Support\ServerFiles;

/**
 * Spawns & Map: <save>_spawnregions.lua, the spawnpoint files it uses, the forced spawn point and Map= list
 * in the .ini. Saving also syncs the custom regions to the other saves, the shared library and media/maps,
 * like v2 did on every change.
 *
 * @property Schema $form
 */
class PzSpawnsPage extends Page implements HasForms
{
    use InteractsWithForms;
    use InteractsWithZomboidServer;

    protected string $view = 'zomboid-config-manager::form-page';

    protected static ?string $slug = 'zomboid-spawns';

    protected static ?int $navigationSort = 54;

    protected static string|BackedEnum|null $navigationIcon = 'tabler-map-pin';

    public ?array $data = [];

    /** As read: regions, spawnpoint files and the two ini keys this page edits. */
    #[Locked]
    public array $loadedRegions = [];

    #[Locked]
    public array $loadedFiles = [];

    #[Locked]
    public array $loadedIni = [];

    #[Locked]
    public array $workshop = [];

    public static function getNavigationLabel(): string
    {
        return 'Zomboid Spawns';
    }

    public function getTitle(): string
    {
        return 'Spawns & map';
    }

    public function getSubheading(): ?string
    {
        return $this->save !== '' ? "Where new characters can start in \"{$this->save}\". Saving also updates the other saves' custom spawns." : null;
    }

    public function mount(): void
    {
        $this->load();
    }

    protected function load(): void
    {
        if (! $this->resolveSave() || $this->save === '') {
            $this->form->fill([]);
            $this->noteCopy();

            return;
        }

        $server = $this->zServer();
        $spawns = $this->repo()->readSpawns($server, $this->save);
        $ini = IniCodec::parse($this->repo()->readIniRaw($server, $this->save));

        $this->loadedRegions = $spawns['spawnRegions'];
        $this->loadedFiles = $spawns['serverSpawnFiles'];
        $this->loadedIni = ['SpawnPoint' => $ini['SpawnPoint'] ?? null, 'Map' => $ini['Map'] ?? null];
        $this->workshop = array_values(array_filter(array_map('trim', explode(';', (string) ($ini['WorkshopItems'] ?? ''))), fn ($v) => $v !== ''));

        $towns = [];
        $custom = [];
        foreach ($this->loadedRegions as $reg) {
            $name = trim((string) ($reg['name'] ?? ''));
            $type = ($reg['type'] ?? 'file') === 'serverfile' ? 'serverfile' : 'file';
            if ($type === 'file' && in_array($name, Defaults::VANILLA_TOWNS, true)) {
                if (($reg['enabled'] ?? true) !== false) {
                    $towns[] = $name;
                }

                continue;
            }
            $file = $type === 'serverfile' ? Names::luaFile((string) ($reg['path'] ?? '')) : '';
            $custom[(string) Str::uuid()] = [
                'name' => $name,
                'type' => $type,
                'path' => $type === 'file' ? (string) ($reg['path'] ?? '') : '',
                'file' => $file,
                'enabled' => ($reg['enabled'] ?? true) !== false,
                'pins' => $type === 'serverfile' ? $this->pinsToRows($this->loadedFiles[$file] ?? []) : [],
            ];
        }

        $sp = array_map('intval', array_pad(explode(',', (string) ($ini['SpawnPoint'] ?? '')), 3, 0));
        $forced = ($sp[0] ?? 0) > 0 || ($sp[1] ?? 0) > 0;

        $this->form->fill([
            'towns' => $towns,
            'regions' => $custom,
            'forced' => $forced,
            'fx' => $forced ? $sp[0] : null,
            'fy' => $forced ? $sp[1] : null,
            'fz' => $forced ? $sp[2] : 0,
            'maps' => array_values(array_filter(array_map('trim', explode(';', (string) ($ini['Map'] ?? 'Muldraugh, KY'))), fn ($v) => $v !== '')) ?: ['Muldraugh, KY'],
        ]);
        $this->noteCopy();
    }

    private function pinsToRows(array $pins): array
    {
        $rows = [];
        foreach ($pins as $pin) {
            if (! is_array($pin)) {
                continue;
            }
            $t = SpawnService::tileOf($pin);
            $rows[(string) Str::uuid()] = [
                'name' => (string) ($pin['name'] ?? ''),
                'profession' => (string) ($pin['profession'] ?? 'unemployed'),
                'x' => $t['x'],
                'y' => $t['y'],
                'z' => $t['z'],
                'enabled' => ($pin['enabled'] ?? true) !== false,
            ];
        }

        return $rows;
    }

    private static function pickToRow(array $p, string $name, string $profession): array
    {
        return [
            'name' => $name,
            'profession' => $profession !== '' ? $profession : 'unemployed',
            'x' => SpawnService::clamp($p['x'] ?? 0),
            'y' => SpawnService::clamp($p['y'] ?? 0),
            'z' => SpawnService::clamp($p['z'] ?? 0, SpawnService::MAX_FLOOR),
            'enabled' => true,
        ];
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
                ...($this->save === '' ? [] : [
                    $this->townsSection(),
                    $this->regionsSection(),
                    $this->forcedSection(),
                    $this->mapsSection(),
                ]),
            ]);
    }

    private function townsSection(): Section
    {
        return Section::make('Spawn towns')
            ->icon('tabler-building-community')
            ->description('The vanilla towns players can pick on the spawn screen.')
            ->schema([
                CheckboxList::make('towns')
                    ->hiddenLabel()
                    ->options(array_combine(Defaults::VANILLA_TOWNS, Defaults::VANILLA_TOWNS))
                    ->columns(['default' => 2, 'md' => 4])
                    ->bulkToggleable(),
            ]);
    }

    private function regionsSection(): Section
    {
        return Section::make('Custom spawn regions')
            ->icon('tabler-map-pins')
            ->description('Your own spawn choices: a list of pins (stored in a spawnpoints file next to the save), or a map folder from a mod.')
            ->headerActions(LabeledActions::row([
                $this->addRegionAction(),
                $this->addFromLibraryAction(),
            ]))
            ->schema([
                Repeater::make('regions')
                    ->hiddenLabel()
                    ->addable(false)
                    ->reorderable()
                    ->collapsible()
                    ->collapsed(fn () => count($this->data['regions'] ?? []) > 3)
                    ->defaultItems(0)
                    ->itemLabel(fn (array $state) => trim(($state['name'] ?? '') ?: 'Unnamed region')
                        . (($state['type'] ?? '') === 'serverfile' ? ' · ' . count($state['pins'] ?? []) . ' ' . Str::plural('pin', count($state['pins'] ?? [])) : ' · map folder')
                        . (($state['enabled'] ?? true) ? '' : ' · off'))
                    ->deleteAction(fn (Action $action) => $action->requiresConfirmation()->modalDescription('Removes the region. Its spawnpoints file is deleted when you save.'))
                    ->extraItemActions([$this->addPinsAction()])
                    ->schema([
                        Grid::make(['default' => 1, 'md' => 6])->schema([
                            TextInput::make('name')->label('Name on the spawn screen')->required()->columnSpan(['default' => 'full', 'md' => 3]),
                            Select::make('type')->label('Kind')->native(false)->selectablePlaceholder(false)->live()->columnSpan(['default' => 'full', 'md' => 2])
                                ->options(['serverfile' => 'Pins', 'file' => 'Map folder (mod)']),
                            Toggle::make('enabled')->label('On')->inline(false)->default(true)->columnSpan(['default' => 'full', 'md' => 1]),
                            TextInput::make('path')->label('Spawnpoints file in the map folder')->placeholder('media/maps/<Folder>/spawnpoints.lua')
                                ->visible(fn (Get $get) => $get('type') === 'file')->required(fn (Get $get) => $get('type') === 'file')->columnSpanFull(),
                            TextInput::make('file')->dehydratedWhenHidden()->label('Pins file (in the server config folder)')
                                ->helperText('Leave empty to name it after the region.')
                                ->visible(fn (Get $get) => $get('type') === 'serverfile' && $this->isExpert())->columnSpanFull(),
                        ]),
                        Repeater::make('pins')
                            ->label('Pins')
                            ->visible(fn (Get $get) => $get('type') === 'serverfile')
                            ->table([
                                TableColumn::make('Label'),
                                TableColumn::make('Profession'),
                                TableColumn::make('X')->width('7rem'),
                                TableColumn::make('Y')->width('7rem'),
                                TableColumn::make('Floor')->width('5.5rem'),
                                TableColumn::make('On')->width('4rem'),
                            ])
                            ->compact()
                            ->reorderable(false)
                            ->defaultItems(0)
                            ->addActionLabel('Add pin by coordinates')
                            ->extraItemActions([$this->pickPinAction()])
                            ->schema([
                                TextInput::make('name')->hiddenLabel()->placeholder('Optional'),
                                Select::make('profession')->hiddenLabel()->options(Defaults::PROFESSIONS)->default('unemployed')->native(false)->selectablePlaceholder(false),
                                TextInput::make('x')->hiddenLabel()->numeric()->integer()->minValue(0)->maxValue(SpawnService::MAX_COORD)->required(),
                                TextInput::make('y')->hiddenLabel()->numeric()->integer()->minValue(0)->maxValue(SpawnService::MAX_COORD)->required(),
                                TextInput::make('z')->hiddenLabel()->numeric()->integer()->minValue(0)->maxValue(SpawnService::MAX_FLOOR)->default(0),
                                Toggle::make('enabled')->hiddenLabel()->default(true),
                            ]),
                    ]),
            ]);
    }

    private function forcedSection(): Section
    {
        return Section::make('Forced spawn point')
            ->icon('tabler-target-arrow')
            ->description('Spawns every new character at one spot and skips the spawn screen. Stored as SpawnPoint in the .ini.')
            ->collapsible()
            ->collapsed(fn () => ! ($this->data['forced'] ?? false))
            ->headerActions(LabeledActions::row([$this->pickForcedAction()]))
            ->columns(['default' => 1, 'sm' => 3])
            ->schema([
                Toggle::make('forced')->label('Force everyone to spawn here')->live()->columnSpanFull(),
                TextInput::make('fx')->label('X')->numeric()->integer()->minValue(0)->maxValue(SpawnService::MAX_COORD)
                    ->visible(fn (Get $get) => $get('forced'))->required(fn (Get $get) => $get('forced')),
                TextInput::make('fy')->label('Y')->numeric()->integer()->minValue(0)->maxValue(SpawnService::MAX_COORD)
                    ->visible(fn (Get $get) => $get('forced'))->required(fn (Get $get) => $get('forced')),
                TextInput::make('fz')->label('Floor')->numeric()->integer()->minValue(0)->maxValue(SpawnService::MAX_FLOOR)
                    ->visible(fn (Get $get) => $get('forced')),
            ]);
    }

    private function mapsSection(): Section
    {
        return Section::make('Map load order')
            ->icon('tabler-stack-2')
            ->description('The Map= line of the .ini. Modded maps must come before "Muldraugh, KY".')
            ->collapsible()
            ->headerActions(LabeledActions::row([$this->detectMapsAction()]))
            ->schema([
                TagsInput::make('maps')->hiddenLabel()->reorderable()->placeholder('Map folder name, then Enter')
                    ->splitKeys(['Enter', ';']),
            ]);
    }

    /* ------------------------------------------------------------------ map pickers */

    private function markers(): array
    {
        $out = [];
        foreach ($this->data['regions'] ?? [] as $reg) {
            foreach ($reg['pins'] ?? [] as $pin) {
                if (is_numeric($pin['x'] ?? null) && is_numeric($pin['y'] ?? null)) {
                    $out[] = ['x' => (int) $pin['x'], 'y' => (int) $pin['y'], 'z' => (int) ($pin['z'] ?? 0), 'label' => trim(($reg['name'] ?? '') . ': ' . (($pin['name'] ?? '') ?: "{$pin['x']}, {$pin['y']}"))];
                }
            }
        }

        return array_slice($out, 0, 500);
    }

    private function placeOptions(): array
    {
        $opts = [];
        foreach (Defaults::locationPresets() as $p) {
            $opts[$p['category']][$p['x'] . ',' . $p['y'] . ',' . ($p['z'] ?? 0)] = $p['name'];
        }

        return $opts;
    }

    private function mapField(string $name, string $mode, ?array $center = null): ViewField
    {
        return ViewField::make($name)
            ->hiddenLabel()
            ->view('zomboid-config-manager::forms.map-field')
            ->viewData(['mode' => $mode, 'markers' => $this->markers(), 'center' => $center ?? ['x' => 10880, 'y' => 10040]]);
    }

    private function addRegionAction(): Action
    {
        return Action::make('addRegion')
            ->label('New region')
            ->icon('tabler-plus')
            ->visible(fn () => $this->canWrite())
            ->modalHeading('New custom spawn region')
            ->modalDescription('Click the map to drop pins; each pin is a spot a character can start at when picking this region.')
            ->modalSubmitActionLabel('Add region')
            ->modalWidth('6xl')
            ->fillForm(['picked' => [], 'profession' => 'unemployed'])
            ->schema([
                Grid::make(3)->schema([
                    TextInput::make('name')->label('Name on the spawn screen')->required()->maxLength(80),
                    Select::make('profession')->label('Profession for these pins')->options(Defaults::PROFESSIONS)->native(false)->selectablePlaceholder(false),
                    Select::make('place')->label('Add a known place')->options($this->placeOptions())->searchable()->live()->dehydrated(false)
                        ->afterStateUpdated(function ($state, Get $get, Set $set) {
                            if ($state) {
                                [$x, $y, $z] = array_map('intval', explode(',', (string) $state));
                                $set('picked', array_merge((array) $get('picked'), [['x' => $x, 'y' => $y, 'z' => $z]]));
                                $set('place', null);
                            }
                        }),
                ]),
                $this->mapField('picked', 'multi'),
            ])
            ->action(function (array $data) {
                $rows = [];
                foreach ((array) ($data['picked'] ?? []) as $p) {
                    $rows[(string) Str::uuid()] = self::pickToRow((array) $p, '', (string) $data['profession']);
                }
                if ($rows === []) {
                    Notification::make()->title('Add at least one pin')->body('Click the map, or add a known place.')->warning()->send();

                    return;
                }
                $this->data['regions'][(string) Str::uuid()] = [
                    'name' => trim((string) $data['name']), 'type' => 'serverfile', 'path' => '', 'file' => '', 'enabled' => true, 'pins' => $rows,
                ];
                Notification::make()->title('Region added')->body('Save to write it to the server.')->success()->send();
            });
    }

    private function addPinsAction(): Action
    {
        return Action::make('addPins')
            ->label('Add pins on the map')
            ->icon('tabler-map-pin-plus')
            ->color('gray')
            ->visible(fn (array $arguments, Repeater $component) => ($component->getRawItemState($arguments['item'])['type'] ?? '') === 'serverfile')
            ->modalHeading(fn (array $arguments, Repeater $component) => 'Add pins to ' . (($component->getRawItemState($arguments['item'])['name'] ?? '') ?: 'this region'))
            ->modalSubmitActionLabel('Add pins')
            ->modalWidth('6xl')
            ->fillForm(['picked' => [], 'profession' => 'unemployed'])
            ->schema(function (array $arguments, Repeater $component) {
                $pins = $component->getRawItemState($arguments['item'])['pins'] ?? [];
                $first = $pins ? reset($pins) : null;

                return [
                    Select::make('profession')->label('Profession for the new pins')->options(Defaults::PROFESSIONS)->native(false)->selectablePlaceholder(false),
                    $this->mapField('picked', 'multi', $first ? ['x' => (int) $first['x'], 'y' => (int) $first['y']] : null),
                ];
            })
            ->action(function (array $data, array $arguments, Repeater $component) {
                $state = $component->getRawState();
                foreach ((array) ($data['picked'] ?? []) as $p) {
                    $state[$arguments['item']]['pins'][(string) Str::uuid()] = self::pickToRow((array) $p, '', (string) $data['profession']);
                }
                $component->rawState($state);
            });
    }

    private function pickPinAction(): Action
    {
        return Action::make('pickPin')
            ->label('Pick on the map')
            ->icon('tabler-map-2')
            ->color('gray')
            ->modalHeading('Move this pin')
            ->modalSubmitActionLabel('Use this spot')
            ->modalWidth('6xl')
            ->fillForm(function (array $arguments, Repeater $component) {
                $row = $component->getRawItemState($arguments['item']);

                return ['picked' => is_numeric($row['x'] ?? null) ? ['x' => (int) $row['x'], 'y' => (int) $row['y'], 'z' => (int) ($row['z'] ?? 0)] : null];
            })
            ->schema(function (array $arguments, Repeater $component) {
                $row = $component->getRawItemState($arguments['item']);

                return [$this->mapField('picked', 'single', is_numeric($row['x'] ?? null) ? ['x' => (int) $row['x'], 'y' => (int) $row['y']] : null)];
            })
            ->action(function (array $data, array $arguments, Repeater $component) {
                $p = (array) ($data['picked'] ?? []);
                if (! isset($p['x'], $p['y'])) {
                    return;
                }
                $state = $component->getRawState();
                $state[$arguments['item']]['x'] = SpawnService::clamp($p['x']);
                $state[$arguments['item']]['y'] = SpawnService::clamp($p['y']);
                $state[$arguments['item']]['z'] = SpawnService::clamp($p['z'] ?? 0, SpawnService::MAX_FLOOR);
                $component->rawState($state);
            });
    }

    private function pickForcedAction(): Action
    {
        return Action::make('pickForced')
            ->label('Pick on the map')
            ->icon('tabler-map-2')
            ->color('gray')
            ->visible(fn () => $this->canWrite())
            ->modalHeading('Forced spawn point')
            ->modalSubmitActionLabel('Use this spot')
            ->modalWidth('6xl')
            ->fillForm(fn () => ['picked' => ($this->data['forced'] ?? false) && is_numeric($this->data['fx'] ?? null)
                ? ['x' => (int) $this->data['fx'], 'y' => (int) $this->data['fy'], 'z' => (int) ($this->data['fz'] ?? 0)] : null])
            ->schema(fn () => [
                Select::make('place')->label('Or start from a known place')->options($this->placeOptions())->searchable()->live()->dehydrated(false)
                    ->afterStateUpdated(function ($state, Set $set) {
                        if ($state) {
                            [$x, $y, $z] = array_map('intval', explode(',', (string) $state));
                            $set('picked', ['x' => $x, 'y' => $y, 'z' => $z]);
                        }
                    }),
                $this->mapField('picked', 'single', ($this->data['forced'] ?? false) && is_numeric($this->data['fx'] ?? null) ? ['x' => (int) $this->data['fx'], 'y' => (int) $this->data['fy']] : null),
            ])
            ->action(function (array $data) {
                $p = (array) ($data['picked'] ?? []);
                if (! isset($p['x'], $p['y'])) {
                    return;
                }
                $this->data['forced'] = true;
                $this->data['fx'] = SpawnService::clamp($p['x']);
                $this->data['fy'] = SpawnService::clamp($p['y']);
                $this->data['fz'] = SpawnService::clamp($p['z'] ?? 0, SpawnService::MAX_FLOOR);
            });
    }

    /* ------------------------------------------------------------------ other section actions */

    private function addFromLibraryAction(): Action
    {
        return Action::make('fromLibrary')
            ->label('From the panel library')
            ->icon('tabler-books')
            ->color('gray')
            ->visible(fn () => $this->canWrite() && app(SpawnService::class)->panelLibrary() !== [])
            ->modalHeading('Add a region from the panel library')
            ->modalDescription('Regions saved on any Zomboid server of this panel.')
            ->modalWidth('md')
            ->schema([
                Select::make('name')->label('Region')->required()->native(false)->searchable()
                    ->options(fn () => collect(app(SpawnService::class)->panelLibrary())->mapWithKeys(fn ($r) => [$r['name'] => $r['name'] . ' (' . count($r['pins']) . ' pins)'])->all()),
            ])
            ->action(function (array $data) {
                $found = collect(app(SpawnService::class)->panelLibrary())->first(fn ($r) => strcasecmp($r['name'], (string) $data['name']) === 0);
                if (! $found) {
                    return;
                }
                $item = [
                    'name' => $found['name'],
                    'type' => $found['type'],
                    'path' => $found['type'] === 'file' ? $found['path'] : '',
                    'file' => $found['type'] === 'serverfile' ? Names::luaFile($found['path']) : '',
                    'enabled' => true,
                    'pins' => $this->pinsToRows($found['pins']),
                ];
                foreach ($this->data['regions'] ?? [] as $key => $reg) {
                    if (strcasecmp((string) ($reg['name'] ?? ''), $found['name']) === 0) {
                        $this->data['regions'][$key] = $item;
                        Notification::make()->title("Replaced \"{$found['name']}\" with the library version")->body('Save to write it.')->success()->send();

                        return;
                    }
                }
                $this->data['regions'][(string) Str::uuid()] = $item;
                Notification::make()->title("Added \"{$found['name']}\"")->body('Save to write it.')->success()->send();
            });
    }

    private function detectMapsAction(): Action
    {
        return Action::make('detectMaps')
            ->label('Find modded maps')
            ->icon('tabler-radar')
            ->color('gray')
            ->visible(fn () => $this->canWrite())
            ->modalHeading('Maps found in installed mods')
            ->modalDescription('Scans the workshop and mods folders (up to 30 workshop items).')
            ->modalSubmitActionLabel('Add selected')
            ->modalWidth('2xl')
            ->schema(function () {
                $found = app(SpawnService::class)->detectModdedMaps($this->zServer(), $this->workshop);
                if ($found === []) {
                    return [Callout::make('No map folders found')->description('Install map mods through Manage Mods, start the server once so it downloads them, then try again.')->info()];
                }

                return [
                    CheckboxList::make('folders')->label('Maps')->required()
                        ->options(collect($found)->mapWithKeys(fn ($m) => [$m['folder'] => $m['title'] . ($m['title'] !== $m['folder'] ? " ({$m['folder']})" : '')])->all())
                        ->descriptions(collect($found)->mapWithKeys(fn ($m) => [$m['folder'] => ($m['workshopId'] !== 'local' ? "Workshop {$m['workshopId']} · " : '') . $m['modName'] . ($m['hasSpawnpoints'] ? ' · has spawn points' : '')])->all()),
                    Toggle::make('addRegion')->label('Also add each as a spawn region (if it has spawn points)')->default(true),
                    Hidden::make('meta')->default(json_encode(collect($found)->keyBy('folder')->all())),
                ];
            })
            ->action(function (array $data) {
                $meta = json_decode((string) ($data['meta'] ?? '{}'), true) ?: [];
                $maps = array_values((array) ($this->data['maps'] ?? []));
                $added = 0;
                foreach ((array) ($data['folders'] ?? []) as $folder) {
                    if (! in_array($folder, $maps, true)) {
                        $at = array_search('Muldraugh, KY', $maps, true);
                        $at === false ? $maps[] = $folder : array_splice($maps, (int) $at, 0, [$folder]);
                        $added++;
                    }
                    $m = $meta[$folder] ?? null;
                    if (($data['addRegion'] ?? false) && $m && $m['hasSpawnpoints']) {
                        $exists = collect($this->data['regions'] ?? [])->contains(fn ($r) => ($r['path'] ?? '') === $m['spawnPath']);
                        if (! $exists) {
                            $this->data['regions'][(string) Str::uuid()] = ['name' => $m['title'], 'type' => 'file', 'path' => $m['spawnPath'], 'file' => '', 'enabled' => true, 'pins' => []];
                        }
                    }
                }
                $this->data['maps'] = $maps;
                Notification::make()->title("Added {$added} " . Str::plural('map', $added))->body('Save to write the changes.')->success()->send();
            });
    }

    /* ------------------------------------------------------------------ building & saving */

    /**
     * Form state -> regions, spawnpoint files, files to delete, ini changes.
     *
     * @return array{regions: array, files: array, orphans: array<int, string>, ini: array<string, string>}
     */
    private function build(array $state): array
    {
        $primary = Names::primarySpawnFile($this->save);
        $regions = [];
        $files = [];

        $loadedTownPaths = [];
        foreach ($this->loadedRegions as $reg) {
            if (($reg['type'] ?? 'file') === 'file' && in_array($reg['name'] ?? '', Defaults::VANILLA_TOWNS, true)) {
                $loadedTownPaths[$reg['name']] = (string) ($reg['path'] ?? '');
            }
        }
        foreach (Defaults::VANILLA_TOWNS as $town) {
            if (in_array($town, (array) ($state['towns'] ?? []), true)) {
                $regions[] = ['name' => $town, 'type' => 'file', 'path' => ($loadedTownPaths[$town] ?? '') ?: "media/maps/{$town}/spawnpoints.lua", 'enabled' => true];
            }
        }

        // A pin's cell/offset split is kept as written when its tile did not move (a file may say cell 11 + 280
        // where the panel would write cell 12 + 24: the same tile), so an unchanged save rewrites nothing.
        $layout = [];
        foreach ($this->loadedFiles as $pins) {
            foreach ((array) $pins as $pin) {
                if (is_array($pin)) {
                    $t = SpawnService::tileOf($pin);
                    $layout[$t['x'] . '|' . $t['y']] ??= array_intersect_key($pin, array_flip(['worldX', 'worldY', 'posX', 'posY']));
                }
            }
        }

        foreach ((array) ($state['regions'] ?? []) as $item) {
            $name = trim((string) ($item['name'] ?? ''));
            $enabled = (bool) ($item['enabled'] ?? true);
            if (($item['type'] ?? 'serverfile') === 'file') {
                $path = trim((string) ($item['path'] ?? ''));
                if ($name !== '' && $path !== '') {
                    $regions[] = ['name' => $name, 'type' => 'file', 'path' => $path, 'enabled' => $enabled];
                }

                continue;
            }

            $file = trim((string) ($item['file'] ?? '')) !== '' ? Names::luaFile((string) $item['file']) : SpawnService::fileForRegionName($name);
            $pins = [];
            foreach ((array) ($item['pins'] ?? []) as $row) {
                if (is_numeric($row['x'] ?? null) && is_numeric($row['y'] ?? null)) {
                    $pin = SpawnService::pinFromTile((int) $row['x'], (int) $row['y'], (int) ($row['z'] ?? 0), (string) ($row['name'] ?? ''), (string) ($row['profession'] ?? 'unemployed'), (bool) ($row['enabled'] ?? true));
                    $pins[] = array_replace($pin, $layout[SpawnService::clamp($row['x']) . '|' . SpawnService::clamp($row['y'])] ?? []);
                }
            }
            $files[$file] = SpawnService::mergePins($files[$file] ?? [], $pins);
            $regions[] = ['name' => $name !== '' ? $name : 'Custom Server Spawns', 'type' => 'serverfile', 'path' => $file, 'enabled' => $enabled];
        }

        $orphans = [];
        foreach (array_keys($this->loadedFiles) as $file) {
            $file = Names::luaFile((string) $file);
            if (! array_key_exists($file, $files)) {
                if ($file === $primary) {
                    $files[$primary] = [];
                } else {
                    $orphans[] = $file;
                }
            }
        }

        $ini = [];
        $spawnPoint = ($state['forced'] ?? false) && is_numeric($state['fx'] ?? null) && is_numeric($state['fy'] ?? null)
            ? SpawnService::clamp($state['fx']) . ',' . SpawnService::clamp($state['fy']) . ',' . SpawnService::clamp($state['fz'] ?? 0, SpawnService::MAX_FLOOR)
            : '0,0,0';
        $loadedSp = $this->loadedIni['SpawnPoint'];
        if ($spawnPoint !== ($loadedSp ?? '0,0,0') && ! ($loadedSp === null && $spawnPoint === '0,0,0')) {
            $ini['SpawnPoint'] = $spawnPoint;
        }
        $map = implode(';', array_values(array_filter(array_map('trim', (array) ($state['maps'] ?? [])), fn ($v) => $v !== '')));
        if ($map !== '' && $map !== ($this->loadedIni['Map'] ?? 'Muldraugh, KY')) {
            $ini['Map'] = $map;
        }

        return ['regions' => $regions, 'files' => $files, 'orphans' => array_values(array_unique($orphans)), 'ini' => $ini];
    }

    private function writeBuilt(array $built): void
    {
        $server = $this->zServer();
        $this->repo()->writeSpawns($server, $this->save, $built['regions'], $built['files']);
        if ($built['ini'] !== []) {
            $this->repo()->setIniKeys($server, $this->save, $built['ini']);
        }
        if ($built['orphans'] !== []) {
            try {
                app(ServerFiles::class)->delete($server, $this->repo()->configDir($server), $built['orphans']);
            } catch (Throwable) {
                // Already gone, or the node refused: the file is unreferenced either way.
            }
        }
    }

    public function save(bool $restart = false): void
    {
        abort_unless($this->canWrite() && $this->save !== '', 403);
        $built = $this->build($this->form->getState());

        $this->beforeSave();
        $warnings = [];
        if ($built['regions'] === [] && ! isset($built['ini']['SpawnPoint']) && ($this->loadedIni['SpawnPoint'] ?? '0,0,0') === '0,0,0') {
            $warnings[] = 'No spawn regions are enabled and there is no forced spawn point: new players will have nowhere to spawn.';
        }

        try {
            $this->writeBuilt($built);
        } catch (Throwable $e) {
            $this->notifyError('Not saved', $e);

            return;
        }

        $this->notifySaved('spawns', $restart, $warnings);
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
                ActionGroup::make([
                    $this->modeAction(),
                    $this->copyPinsAction(),
                    $this->deployModAction(),
                    $this->zipAction(),
                    $this->forgetLibraryAction(),
                ])->dropdown(false),
                ActionGroup::make([
                    $this->rawRegionsAction(),
                    $this->rawPointsAction(),
                    Action::make('reload')
                        ->label('Reload from server')
                        ->icon('tabler-refresh')
                        ->tooltip('Read the files again and discard unsaved changes')
                        ->action(fn () => $this->reloadFromServer()),
                ])->dropdown(false),
            ])->label('More')->icon('tabler-dots-vertical')->color('gray')->button(),
        ]);
    }

    /* ------------------------------------------------------------------ tools */

    private function copyPinsAction(): Action
    {
        return Action::make('copyPins')
            ->label('Separate pins files')
            ->icon('tabler-files')
            ->visible(fn () => ! $this->isOffline() && $this->canWrite() && $this->save !== '')
            ->requiresConfirmation()
            ->modalDescription('Writes each custom region\'s enabled pins to custom_<region>_spawnpoints.lua and points the region at it. This saves the spawns now.')
            ->action(function () {
                $built = $this->build($this->form->getState());
                try {
                    $count = app(SpawnService::class)->copyPinsToRegions($this->zServer(), $built['regions'], $built['files']);
                    if ($count === 0) {
                        Notification::make()->title('No custom pins to copy')->body('Add at least one enabled pin first.')->warning()->send();

                        return;
                    }
                    $this->writeBuilt($built);
                } catch (Throwable $e) {
                    $this->notifyError('Not copied', $e);

                    return;
                }
                Notification::make()->title("Copied {$count} " . Str::plural('region', $count) . ' to their own files')->success()->send();
                $this->load();
            });
    }

    private function deployModAction(): Action
    {
        return Action::make('deployMod')
            ->label('Install spawns mod')
            ->icon('tabler-package-export')
            ->visible(fn () => ! $this->isOffline() && $this->canWrite() && $this->save !== '')
            ->requiresConfirmation()
            ->modalHeading('Install the CustomServerSpawns mod on the server?')
            ->modalDescription('Writes mods/CustomServerSpawns/42/ with a map folder (map.info, thumbnail, spawnpoints.lua) per custom region, so the regions show on the spawn screen with a preview, and adds the mod to Mods=. Uses the regions as they are in the form; save them too.')
            ->action(function () {
                $built = $this->build($this->form->getState());
                try {
                    $result = app(SpawnService::class)->deployMod($this->zServer(), $built['regions'], $built['files']);
                    if ($result['regions'] === 0) {
                        Notification::make()->title('No custom pins to package')->body('Add at least one enabled pin first.')->warning()->send();

                        return;
                    }
                    $this->ensureModListed();
                } catch (Throwable $e) {
                    $this->notifyError('Mod not installed', $e);

                    return;
                }
                Notification::make()->title("Installed the spawns mod ({$result['regions']} " . Str::plural('region', $result['regions']) . ')')->body('Restart the server to load it.')->success()->send();
            });
    }

    private function ensureModListed(): void
    {
        $server = $this->zServer();
        $ini = IniCodec::parse($this->repo()->readIniRaw($server, $this->save));
        $mods = array_values(array_filter(array_map('trim', explode(';', (string) ($ini['Mods'] ?? ''))), fn ($v) => $v !== ''));
        if (! in_array(SpawnService::MOD_ID, $mods, true) && ! in_array('\\' . SpawnService::MOD_ID, $mods, true)) {
            $mods[] = SpawnService::MOD_ID;
            $this->repo()->setIniKeys($server, $this->save, ['Mods' => implode(';', $mods)]);
        }
    }

    private function zipAction(): Action
    {
        return Action::make('zip')
            ->label('Spawns mod (.zip)')
            ->icon('tabler-download')
            ->visible(fn () => $this->save !== '')
            ->action(function () {
                $built = $this->build($this->form->getRawState());
                $zip = app(SpawnService::class)->modZip($built['regions'], $built['files']);
                if ($zip === null) {
                    Notification::make()->title('No custom pins to export')->body('Add at least one enabled pin first.')->warning()->send();

                    return null;
                }

                return response()->streamDownload(function () use ($zip) {
                    readfile($zip);
                    @unlink($zip);
                }, 'CustomServerSpawns_B42_Mod.zip', ['Content-Type' => 'application/zip']);
            });
    }

    private function forgetLibraryAction(): Action
    {
        return Action::make('forgetLibrary')
            ->label('Remove a region from the panel library')
            ->icon('tabler-books-off')
            ->color('danger')
            ->visible(fn () => $this->canWrite() && app(SpawnService::class)->panelLibrary() !== [])
            ->modalDescription('The library is shared by every Zomboid server on this panel. Saves that use the region keep it.')
            ->modalWidth('md')
            ->schema([
                Select::make('name')->label('Region')->required()->native(false)
                    ->options(fn () => collect(app(SpawnService::class)->panelLibrary())->mapWithKeys(fn ($r) => [$r['name'] => $r['name']])->all()),
            ])
            ->action(function (array $data) {
                app(SpawnService::class)->deleteFromPanelLibrary((string) $data['name']);
                Notification::make()->title("Removed \"{$data['name']}\" from the library")->success()->send();
            });
    }

    private function rawRegionsAction(): Action
    {
        return Action::make('rawRegions')
            ->label('Edit raw spawnregions.lua')
            ->icon('tabler-code')
            ->visible(fn () => ! $this->isOffline() && $this->isExpert() && $this->canWrite() && $this->save !== '')
            ->modalHeading(fn () => "{$this->save}_spawnregions.lua")
            ->modalDescription('Writing replaces any unsaved changes in the form. Pins stay in their files.')
            ->modalSubmitActionLabel('Write file')
            ->modalWidth('5xl')
            ->fillForm(fn () => ['raw' => app(ZomboidLuaSerializer::class)->serializeSpawnRegions($this->build($this->form->getRawState())['regions'])])
            ->schema([CodeEditor::make('raw')->hiddenLabel()->required()])
            ->action(function (array $data) {
                $regions = app(ZomboidLuaSerializer::class)->parseSpawnRegions((string) $data['raw']);
                $built = $this->build($this->form->getRawState());
                try {
                    $this->repo()->writeSpawns($this->zServer(), $this->save, $regions, $built['files']);
                } catch (Throwable $e) {
                    $this->notifyError('Not saved', $e);

                    return;
                }
                $this->notifySaved("{$this->save}_spawnregions.lua", false);
                $this->load();
            });
    }

    private function rawPointsAction(): Action
    {
        return Action::make('rawPoints')
            ->label('Edit a raw spawnpoints file')
            ->icon('tabler-file-code')
            ->visible(fn () => ! $this->isOffline() && $this->isExpert() && $this->canWrite() && $this->save !== '')
            ->modalHeading('Spawnpoints file')
            ->modalDescription('Writing replaces any unsaved changes in the form.')
            ->modalSubmitActionLabel('Write file')
            ->modalWidth('5xl')
            ->fillForm(function () {
                $files = $this->build($this->form->getRawState())['files'];
                $first = array_key_first($files) ?? Names::primarySpawnFile($this->save);

                return ['file' => $first, 'raw' => app(ZomboidLuaSerializer::class)->serializeSpawnPoints($files[$first] ?? [])];
            })
            ->schema([
                Select::make('file')->label('File')->required()->native(false)->live()
                    ->options(fn () => collect(array_keys($this->build($this->form->getRawState())['files']))->mapWithKeys(fn ($f) => [$f => $f])->all())
                    ->afterStateUpdated(fn ($state, Set $set) => $set('raw', app(ZomboidLuaSerializer::class)->serializeSpawnPoints($this->build($this->form->getRawState())['files'][$state] ?? []))),
                CodeEditor::make('raw')->hiddenLabel()->required(),
            ])
            ->action(function (array $data) {
                $built = $this->build($this->form->getRawState());
                $built['files'][Names::luaFile((string) $data['file'])] = app(ZomboidLuaSerializer::class)->parseSpawnPoints((string) $data['raw']);
                try {
                    $this->writeBuilt($built);
                } catch (Throwable $e) {
                    $this->notifyError('Not saved', $e);

                    return;
                }
                $this->notifySaved((string) $data['file'], false);
                $this->load();
            });
    }
}
