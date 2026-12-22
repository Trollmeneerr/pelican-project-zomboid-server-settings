<?php

namespace ZomboidConfigManager\Filament\Server\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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
use ZomboidConfigManager\Services\PresetStore;
use ZomboidConfigManager\Support\IniCodec;
use ZomboidConfigManager\Support\LabeledActions;

/**
 * Server Settings: <save>.ini. Saving merges only the keys changed here onto the file as it is on disk,
 * so Mods= written by the Mod Manager (or another tab) in the meantime is kept.
 *
 * @property Schema $form
 */
class PzServerSettingsPage extends Page implements HasForms
{
    use InteractsWithForms;
    use InteractsWithZomboidServer;

    protected string $view = 'zomboid-config-manager::form-page';

    protected static ?string $slug = 'zomboid-server-settings';

    protected static ?int $navigationSort = 52;

    protected static string|BackedEnum|null $navigationIcon = 'tabler-server-cog';

    public ?array $data = [];

    /** The ini as read when the page loaded: the base of the three-way merge. */
    #[Locked]
    public array $loaded = [];

    /** Keys a loaded preset sets that have no field on screen (applied on save). */
    #[Locked]
    public array $pending = [];

    /** Keys a preset should not change unless asked: identity, ports and the lists other pages own. */
    private const KEEP_ON_PRESET = ['PublicName', 'PublicDescription', 'Password', 'DefaultPort', 'UDPPort', 'RCONPort', 'RCONPassword', 'SteamPort1', 'SteamPort2', 'ServerPlayerID', 'ResetID', 'Mods', 'WorkshopItems', 'Map', 'DiscordToken', 'DiscordChatChannel', 'DiscordLogChannel'];

    public static function getNavigationLabel(): string
    {
        return 'Zomboid Settings';
    }

    public function getTitle(): string
    {
        return 'Server settings';
    }

    public function getSubheading(): ?string
    {
        return $this->save !== '' ? "{$this->save}.ini · changes are written when you save; restart the server to apply them." : null;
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

        $this->loaded = IniCodec::parse($this->repo()->readIniRaw($this->zServer(), $this->save));
        $this->form->fill(['ini' => $this->formValues($this->loaded), 'other' => $this->otherKeys($this->loaded)]);
        $this->noteCopy();
    }

    /**
     * Ini text -> form state. Toggles get real bools here: Filament's Toggle casts its state with boolval() on fill,
     * which would turn the string "false" into true before any hydration hook runs.
     */
    private function formValues(array $ini): array
    {
        static $boolKeys = null;
        if ($boolKeys === null) {
            $boolKeys = [];
            $map = Defaults::iniFields();
            $walk = function ($node) use (&$walk, &$boolKeys) {
                if (is_array($node) && isset($node[0], $node[2]) && is_string($node[0]) && $node[2] === 'bool') {
                    $boolKeys[$node[0]] = true;
                } elseif (is_array($node)) {
                    foreach ($node as $child) {
                        $walk($child);
                    }
                }
            };
            $walk([$map['easy'], $map['tabs']]);
        }
        foreach ($ini as $key => $value) {
            if (isset($boolKeys[$key]) && ! is_bool($value)) {
                $v = strtolower(trim((string) $value));
                $ini[$key] = $v === '' ? null : in_array($v, ['true', '1', 'yes', 'on'], true);
            }
        }

        return $ini;
    }

    /* ------------------------------------------------------------------ form */

    public function form(Schema $schema): Schema
    {
        $map = Defaults::iniFields();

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
                Callout::make('Preset loaded')
                    ->description('Review the values, then save to write them to the server.')
                    ->info()
                    ->visible(fn () => $this->pending !== []),
                ...($this->isExpert() ? [$this->expertTabs($map)] : $this->easySections($map)),
            ]);
    }

    /** @return array<int, Component> */
    private function easySections(array $map): array
    {
        $sections = [];
        foreach ($map['easy'] as $title => $fields) {
            $sections[] = Section::make($title)
                ->columns(['default' => 1, 'sm' => 2, 'xl' => 3])
                ->visible(fn () => $this->save !== '')
                ->schema(array_map(fn ($f) => $this->field(...$f), $fields));
        }
        $sections[] = $this->managedElsewhere();

        return $sections;
    }

    private function expertTabs(array $map): Tabs
    {
        $tabs = [];
        foreach ($map['tabs'] as $key => $tab) {
            $tabs[] = Tab::make($tab['label'])->key($key)->icon($tab['icon'])->columns(['default' => 1, 'sm' => 2, 'xl' => 3])
                ->schema(array_map(fn ($f) => $this->field(...$f), $tab['fields']));
        }
        $tabs[] = Tab::make('Other keys')->key('other')->icon('tabler-list-details')->schema([
            KeyValue::make('other')
                ->hiddenLabel()
                ->keyLabel('Key')
                ->valueLabel('Value')
                ->addActionLabel('Add key')
                ->helperText('Every key in the file that has no field on the other tabs. Removing a row removes the line from the file.'),
            $this->managedElsewhere(),
        ]);

        return Tabs::make('Settings')->persistTabInQueryString('tab')->visible(fn () => $this->save !== '')->tabs($tabs);
    }

    private function managedElsewhere(): Callout
    {
        return Callout::make('Edited on other pages')
            ->icon('tabler-info-circle')
            ->color('gray')
            ->description(function () {
                $ini = $this->loaded;
                $mods = count(array_filter(explode(';', (string) ($ini['Mods'] ?? '')), fn ($v) => trim($v) !== ''));
                $ws = count(array_filter(explode(';', (string) ($ini['WorkshopItems'] ?? '')), fn ($v) => trim($v) !== ''));
                $kit = count(array_filter(explode(',', (string) ($ini['SpawnItems'] ?? '')), fn ($v) => trim($v) !== ''));

                return "Mods ({$mods}) and workshop items ({$ws}): Manage Mods. Map list and forced spawn point: Spawns & Map. Starter kit ({$kit} items): Sandbox.";
            })
            ->visible(fn () => $this->save !== '');
    }

    private function field(string $key, string $label, string $type, array $extra = []): Component
    {
        $path = 'ini.' . $key;
        $span = ($extra['span'] ?? null) === 'full' ? 'full' : 1;
        $hint = $this->isExpert() ? $key : null;

        return match ($type) {
            'bool' => Toggle::make($path)->label($label)->hint($hint)
                                ->dehydrateStateUsing(fn ($state) => $state === null ? null : ($state ? 'true' : 'false')),
            'select' => Select::make($path)->label($label)->hint($hint)->options($extra)->native(false)->placeholder('Game default'),
            'number' => TextInput::make($path)->label($label)->hint($hint)->numeric()->minValue($extra['min'] ?? null)->maxValue($extra['max'] ?? null),
            'password' => TextInput::make($path)->label($label)->hint($hint)->password()->revealable()->autocomplete('new-password'),
            'textarea' => Textarea::make($path)->label($label)->hint($hint)->rows(2)->columnSpan($span),
            default => TextInput::make($path)->label($label)->hint($hint)->columnSpan($span),
        };
    }

    /** Keys with no field anywhere (and not owned by another page). */
    private function otherKeys(array $ini): array
    {
        $map = Defaults::iniFields();
        $known = array_keys($map['managed_elsewhere']);
        foreach ($map['tabs'] as $tab) {
            foreach ($tab['fields'] as $f) {
                $known[] = $f[0];
            }
        }

        return array_diff_key($ini, array_flip($known));
    }

    /* ------------------------------------------------------------------ saving */

    /** The loaded ini with the form (and a loaded preset) applied. */
    private function edited(array $state): array
    {
        $edited = array_merge($this->loaded, $this->pending);

        foreach ((array) ($state['ini'] ?? []) as $key => $value) {
            if ($value === null && ! array_key_exists($key, $this->loaded) && ! array_key_exists($key, $this->pending)) {
                continue; // A field for a key the file does not have, left untouched.
            }
            $edited[$key] = IniCodec::scalar($value);
        }

        if ($this->isExpert()) {
            $other = (array) ($state['other'] ?? []);
            foreach (array_keys($this->otherKeys($this->loaded)) as $key) {
                if (! array_key_exists($key, $other)) {
                    unset($edited[$key]);
                }
            }
            foreach ($other as $key => $value) {
                $key = trim((string) $key);
                if ($key !== '' && preg_match('/^[A-Za-z0-9_.]+$/', $key)) {
                    $edited[$key] = str_replace(["\r", "\n"], ' ', (string) $value);
                }
            }
        }

        return $edited;
    }

    public function save(bool $restart = false): void
    {
        abort_unless($this->canWrite() && $this->save !== '', 403);
        $state = $this->form->getState();
        $this->beforeSave();

        try {
            $this->repo()->writeIni($this->zServer(), $this->save, $this->loaded, $this->edited($state));
        } catch (Throwable $e) {
            $this->notifyError('Not saved', $e);

            return;
        }

        $this->notifySaved("{$this->save}.ini", $restart);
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
            ->label('Load preset or server')
            ->icon('tabler-file-import')
            ->visible(fn () => $this->canWrite() && $this->save !== '')
            ->modalHeading('Load settings')
            ->modalDescription('Fills the form; nothing is written until you save.')
            ->modalSubmitActionLabel('Load')
            ->modalWidth('lg')
            ->schema([
                Select::make('source')
                    ->label('Settings from')
                    ->required()
                    ->searchable()
                    ->native(false)
                    ->options(function () {
                        $opts = ['Built in' => ['builtin:default' => 'Build 42 defaults', 'builtin:goobers' => 'Goobers (custom B42)']];
                        if ($custom = $this->presets()->listIni()) {
                            $opts['Your presets'] = collect($custom)->mapWithKeys(fn ($p) => ["custom:{$p}" => $p])->all();
                        }
                        if ($other = $this->presets()->otherServerInis($this->zServer(), auth()->user())) {
                            $opts['Other servers'] = collect($other)->mapWithKeys(fn ($label, $ref) => ["server:{$ref}" => $label])->all();
                        }

                        return $opts;
                    }),
                Checkbox::make('keepIdentity')
                    ->label("Keep this server's name, passwords, ports, mods and maps")
                    ->default(true),
            ])
            ->action(function (array $data) {
                [$kind, $ref] = array_pad(explode(':', (string) $data['source'], 2), 2, '');
                $raw = match ($kind) {
                    'builtin' => $ref === 'goobers' ? Defaults::goobers($this->save)['iniRaw'] : Defaults::iniRaw(),
                    'custom' => $this->presets()->loadIniRaw($ref),
                    'server' => $this->presets()->otherServerIniRaw($ref, auth()->user()),
                    default => '',
                };
                $parsed = IniCodec::parse($raw);
                if ($parsed === []) {
                    Notification::make()->title('That preset is empty or could not be read')->danger()->send();

                    return;
                }
                if ($data['keepIdentity'] ?? true) {
                    $parsed = array_diff_key($parsed, array_flip(self::KEEP_ON_PRESET));
                }

                $this->pending = $parsed;
                $current = (array) ($this->form->getRawState()['ini'] ?? []);
                $this->form->fill(['ini' => $this->formValues(array_merge($current, $parsed)), 'other' => $this->otherKeys(array_merge($this->loaded, $parsed))]);
                Notification::make()->title('Loaded ' . count($parsed) . ' settings')->body('Review them, then save.')->info()->send();
            });
    }

    private function savePresetAction(): Action
    {
        return Action::make('savePreset')
            ->label('Save as preset')
            ->icon('tabler-bookmark-plus')
            ->visible(fn () => $this->canWrite() && $this->save !== '')
            ->modalHeading('Save these settings as a preset')
            ->modalDescription('Presets are shared by every server on this panel.')
            ->modalWidth('md')
            ->schema([
                TextInput::make('name')->label('Preset name')->required()->maxLength(64),
            ])
            ->action(function (array $data) {
                $edited = $this->edited($this->form->getState());
                $name = $this->presets()->saveIni($data['name'], $edited, $this->repo()->readIniRaw($this->zServer(), $this->save));
                Notification::make()->title("Saved preset \"{$name}\"")->success()->send();
            });
    }

    private function deletePresetAction(): Action
    {
        return Action::make('deletePreset')
            ->label('Delete a preset')
            ->icon('tabler-bookmark-minus')
            ->color('danger')
            ->visible(fn () => $this->canWrite() && $this->presets()->listIni() !== [])
            ->modalHeading('Delete a preset')
            ->modalWidth('md')
            ->schema([
                Select::make('name')->label('Preset')->required()->native(false)
                    ->options(fn () => collect($this->presets()->listIni())->mapWithKeys(fn ($p) => [$p => $p])->all()),
            ])
            ->action(function (array $data) {
                $this->presets()->deleteIni($data['name']);
                Notification::make()->title("Deleted preset \"{$data['name']}\"")->success()->send();
            });
    }

    private function rawAction(): Action
    {
        return Action::make('raw')
            ->label('Edit the raw file')
            ->icon('tabler-code')
            ->visible(fn () => ! $this->isOffline() && $this->isExpert() && $this->canWrite() && $this->save !== '')
            ->modalHeading(fn () => "{$this->save}.ini")
            ->modalDescription('Saving here writes the text as-is and replaces any unsaved changes in the form.')
            ->modalSubmitActionLabel('Write file')
            ->modalWidth('5xl')
            ->fillForm(fn () => ['raw' => $this->repo()->readIniRaw($this->zServer(), $this->save)])
            ->schema([
                CodeEditor::make('raw')->hiddenLabel()->required(),
            ])
            ->action(function (array $data) {
                try {
                    $this->repo()->writeIni($this->zServer(), $this->save, [], [], (string) $data['raw']);
                } catch (Throwable $e) {
                    $this->notifyError('Not saved', $e);

                    return;
                }
                $this->notifySaved("{$this->save}.ini", false);
                $this->load();
            });
    }
}
