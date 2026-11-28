<?php

namespace ZomboidConfigManager\Filament\Server\Pages;

use App\Models\Server;
use App\Repositories\Daemon\DaemonPowerRepository;
use App\Repositories\Daemon\DaemonServerRepository;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Throwable;
use ZomboidConfigManager\Services\ZomboidConfigService;
use ZomboidConfigManager\Services\ZomboidLuaSerializer;

class ZomboidConfigManagerPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';
    protected static ?string $navigationLabel = 'Zomboid Config';
    protected static ?string $title = 'Zomboid Config Manager';
    protected static ?string $slug = 'zomboid-config';
    protected static ?int $navigationSort = 50;
    protected string $view = 'zomboid-config-manager::filament.server.pages.zomboid-config-manager';

    /** Experience Mode: 'easy' (curated tabs) | 'expert' (all keys, sub-tabs & raw editors) */
    public string $uiMode = 'easy';

    /** Relative path inside container volume (e.g. ".cache/Server") */
    public string $serverConfigDir = '.cache/Server';
    public string $eggServerName = 'Pelican';

    /** Node & Power State */
    public bool $nodeUnreachable = false;
    public string $nodeError = '';
    public string $serverPowerState = 'unknown';

    /** @var array<int, string> */
    public array $availableSaves = [];
    public string $selectedSave = '';

    // Navigation, Search & Raw Toggles (tabs stay visible in both Easy and Expert modes)
    public string $activeTab = 'ini'; // ini | sandbox | spawn
    public string $activeIniSubTab = 'general';
    public string $activeSandboxSubTab = 'zombies';
    public string $activeSandboxModTab = '';
    public string $searchQuery = '';
    public string $selectedPreset = '';
    /** @var array<int, string> */
    public array $customSandboxPresets = [];
    public string $newSandboxPresetName = '';

    public bool $rawIniMode = false;
    public bool $rawSandboxMode = false;
    public bool $rawSpawnMode = false;
    public bool $rawSpawnPointsMode = false;
    public bool $modsModified = false;

    // Structured & Raw Data
    public array $iniData = [];
    public string $rawIniContent = '';

    public array $sandboxData = [];
    public array $customSandboxTypes = [];
    public string $rawSandboxContent = '';

    public array $spawnRegions = [];
    public string $rawSpawnContent = '';

    public array $spawnPoints = [];
    public string $rawSpawnPointsContent = '';

    /** @var array<string, array<int, array<string, mixed>>> */
    public array $serverSpawnFiles = [];
    public string $rawSpawnPointsFile = '';

    // Dedicated Mod, Workshop & Map Lists (synced to iniData)
    public array $modIds = [];
    public array $workshopIds = [];
    public array $mapList = [];
    public string $bulkModsInput = '';
    public string $bulkWorkshopInput = '';
    public string $newMapInput = '';
    public bool $b42BackslashPrefix = false;

    // Auto-Detected Modded Maps
    /** @var array<int, array<string, mixed>> */
    public array $detectedModMaps = [];
    public bool $modMapsScanned = false;

    // Interactive Location / Zone / Custom Spawn Editor State (shared by Tab 4 & Popup Modal)
    public bool $showLocationModal = false;
    public string $locationActionType = 'custom_coords'; // custom_coords | forced_spawn | spawn_region | mod_map
    public string $locationPresetSearch = '';
    public string $locationPresetChoice = 'custom';
    public string $locDisplayName = '';
    public string $locMapFolder = 'Muldraugh, KY';
    public string $locSourceType = 'file';
    public string $locLuaPath = 'media/maps/Muldraugh, KY/spawnpoints.lua';
    public int|string $locTileX = '';
    public int|string $locTileY = '';
    public int|string $locTileZ = 0;
    public string $locProfession = 'unemployed';
    public bool $locAlsoAddMapFolder = true;
    public string $liveMapProvider = 'projectzomboidmap'; // projectzomboidmap | b42map | custom
    public string $customLiveMapBaseUrl = '';
    public string $pasteCoordsInput = 'https://projectzomboidmap.com/#8130x11735x5';
    public ?string $editingPinFile = null;
    public ?int $editingPinIndex = null;
    public ?int $editingRegionIndex = null;
    public string $locTargetServerFile = '';
    public string $locPinName = '';
    /** @var array<int, array{name: string, profession: string, worldX: int, worldY: int, posX: int, posY: int, posZ: int}> */
    public array $locRegionPins = [];
    public ?int $editingStagedPinIndex = null;

    // Create / Clone Save Modal State
    public bool $showCreateModal = false;
    public string $newSaveName = '';
    public string $newSavePreset = 'default'; // default | goobers
    public string $cloneFromSave = '';

    protected static array $zomboidServerCache = [];

    public static function isZomboidServer(?Server $server = null): bool
    {
        try {
            $server ??= Filament::getTenant();

            if (! $server instanceof Server) {
                return false;
            }

            if (array_key_exists($server->id, static::$zomboidServerCache)) {
                return static::$zomboidServerCache[$server->id];
            }

            try {
                $server->loadMissing('egg');
            } catch (Throwable) {
            }

            $egg = $server->egg ?? null;

            $chunks = [
                (string) ($egg?->name ?? ''),
                (string) ($egg?->description ?? ''),
                (string) ($egg?->startup ?? ''),
                (string) ($server->startup ?? ''),
                is_array($egg?->tags ?? null) ? implode(' ', $egg->tags) : (string) ($egg?->tags ?? ''),
                is_array($egg?->docker_images ?? null) ? implode(' ', array_values($egg->docker_images)) : (string) ($egg?->docker_images ?? ''),
            ];

            try {
                $server->loadMissing('variables');
                foreach ($server->variables ?? [] as $variable) {
                    $chunks[] = (string) ($variable->env_variable ?? '');
                    $chunks[] = (string) ($variable->server_value ?? $variable->default_value ?? '');
                }
            } catch (Throwable) {
            }

            $haystack = strtolower(implode(' ', $chunks));

            $isZomboid = str_contains($haystack, 'zomboid')
                || str_contains($haystack, '380870')
                || str_contains($haystack, '108600');

            return static::$zomboidServerCache[$server->id] = $isZomboid;
        } catch (Throwable) {
            return true;
        }
    }

    public static function canAccess(): bool
    {
        return parent::canAccess() && static::isZomboidServer();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(ZomboidConfigService $service): void
    {
        $this->refreshFromNode($service, false);
    }

    public function setUiMode(string $mode): void
    {
        if (in_array($mode, ['easy', 'expert'], true)) {
            $this->uiMode = $mode;
            if ($mode === 'easy') {
                $this->rawIniMode = false;
                $this->rawSandboxMode = false;
                $this->rawSpawnMode = false;
                $this->rawSpawnPointsMode = false;
            }
        }
    }

    public function refreshFromNode(ZomboidConfigService $service, bool $notify = true): void
    {
        $server = $this->getServer();
        $this->serverConfigDir = $service->resolveServerConfigDir($server);
        $this->eggServerName = $service->resolveEggServerName($server);

        $discovery = $service->discoverSaves($server, $this->serverConfigDir);
        $this->nodeUnreachable = $discovery['unreachable'];
        $this->nodeError = $discovery['error'];
        $this->availableSaves = $discovery['saves'];
        $this->customSandboxPresets = !$this->nodeUnreachable
            ? $service->listSandboxPresets($server, $this->serverConfigDir)
            : [];

        $this->detectServerPowerState($server);

        if ($this->nodeUnreachable) {
            if ($notify) {
                Notification::make()
                    ->title('Wings node unreachable')
                    ->body($this->nodeError !== '' ? $this->nodeError : 'Connection timed out while contacting Wings.')
                    ->danger()
                    ->send();
            }
            return;
        }

        if (!empty($this->availableSaves)) {
            if ($this->selectedSave === '' || !in_array($this->selectedSave, $this->availableSaves, true)) {
                if (in_array('Goobers', $this->availableSaves, true)) {
                    $this->selectedSave = 'Goobers';
                } elseif (in_array($this->eggServerName, $this->availableSaves, true)) {
                    $this->selectedSave = $this->eggServerName;
                } elseif (in_array('Pelican', $this->availableSaves, true)) {
                    $this->selectedSave = 'Pelican';
                } elseif (in_array('servertest', $this->availableSaves, true)) {
                    $this->selectedSave = 'servertest';
                } else {
                    $this->selectedSave = $this->availableSaves[0];
                }
            }

            $this->loadSelectedSave($service);
        }

        if ($notify) {
            Notification::make()
                ->title('Synced with ' . $this->serverConfigDir)
                ->success()
                ->send();
        }
    }

    public function updatedSelectedSave(ZomboidConfigService $service): void
    {
        if ($this->selectedSave !== '') {
            $this->loadSelectedSave($service);
            Notification::make()
                ->title("Loaded save: {$this->selectedSave}")
                ->success()
                ->send();
        }
    }

    public function updatedNewSavePreset(): void
    {
        if ($this->cloneFromSave === '' && trim($this->newSaveName) === '') {
            $this->newSaveName = $this->newSavePreset === 'goobers' ? 'Goobers' : $this->eggServerName;
        }
    }

    public function loadSelectedSave(ZomboidConfigService $service): void
    {
        if ($this->selectedSave === '') {
            return;
        }

        try {
            $server = $this->getServer();
            $loaded = $service->loadSaveConfigs($server, $this->selectedSave, $this->serverConfigDir);

            $this->iniData = $loaded['iniData'];
            $this->rawIniContent = $loaded['iniRaw'];

            $this->sandboxData = $loaded['sandboxData'];
            $this->rawSandboxContent = $loaded['sandboxRaw'];
            $this->captureCustomSandboxTypes();
            $this->activeSandboxModTab = '';

            $this->spawnRegions = $loaded['spawnRegions'];
            $this->rawSpawnContent = $loaded['spawnRaw'];

            $this->serverSpawnFiles = $loaded['serverSpawnFiles'] ?? [];
            $primaryFile = $this->primarySpawnPointsFile();
            if (!array_key_exists($primaryFile, $this->serverSpawnFiles)) {
                $this->serverSpawnFiles[$primaryFile] = $loaded['spawnPoints'] ?? [];
            }
            $this->spawnPoints = array_values($this->serverSpawnFiles[$primaryFile]);
            $this->rawSpawnPointsFile = $primaryFile;
            $this->rawSpawnPointsContent = $loaded['spawnPointsRaw'];

            $this->modsModified = false;
            $this->syncListsFromIni();
        } catch (Throwable $e) {
            Notification::make()
                ->title("Failed to load {$this->selectedSave}")
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    // --- Auto-Detect Modded Maps ---

    public function scanForModdedMaps(ZomboidConfigService $service, bool $notify = true): void
    {
        try {
            $server = $this->getServer();
            $this->detectedModMaps = $service->detectModdedMaps($server, $this->workshopIds);
            $this->modMapsScanned = true;

            if ($notify) {
                $count = count($this->detectedModMaps);
                Notification::make()
                    ->title($count > 0 ? "Detected {$count} modded map(s)" : 'No modded maps found in installed mods')
                    ->body($count > 0 ? 'Select any detected map from the Location Presets dropdown or enable it below.' : 'Install map Workshop mods first, then click Auto-Detect Maps.')
                    ->info()
                    ->send();
            }
        } catch (Throwable $e) {
            $this->modMapsScanned = true;
            if ($notify) {
                Notification::make()
                    ->title('Could not scan modded maps')
                    ->body($e->getMessage())
                    ->warning()
                    ->send();
            }
        }
    }

    public function applyDetectedModMap(string $folder, string $title = '', bool $addSpawn = true): void
    {
        $cleanFolder = trim($folder);
        if ($cleanFolder === '') {
            return;
        }

        if (!in_array($cleanFolder, $this->mapList, true)) {
            $muldraughIdx = array_search('Muldraugh, KY', $this->mapList, true);
            if ($muldraughIdx !== false) {
                array_splice($this->mapList, $muldraughIdx, 0, [$cleanFolder]);
            } else {
                $this->mapList[] = $cleanFolder;
            }
            $this->modsModified = true;
            $this->syncListsToIni();
        }

        if ($addSpawn) {
            $spawnPath = "media/maps/{$cleanFolder}/spawnpoints.lua";
            $exists = false;
            foreach ($this->spawnRegions as $reg) {
                if (($reg['path'] ?? '') === $spawnPath || ($reg['name'] ?? '') === ($title !== '' ? $title : $cleanFolder)) {
                    $exists = true;
                    break;
                }
            }
            if (!$exists) {
                $this->spawnRegions[] = [
                    'name' => $title !== '' ? $title : $cleanFolder,
                    'type' => 'file',
                    'path' => $spawnPath,
                    'enabled' => true,
                ];
                $this->persistSharedCustomSpawns();
            }
        }

        Notification::make()
            ->title("Added modded map: {$cleanFolder}")
            ->body('Click Save Configs to write changes to the server.')
            ->success()
            ->send();
    }

    // --- Interactive Map, Location Presets & Popup Modal ---

    public function openLocationModal(string $defaultAction = 'custom_coords'): void
    {
        $service = app(ZomboidConfigService::class);
        $this->locationActionType = $defaultAction !== '' ? $defaultAction : 'custom_coords';
        $this->locationPresetSearch = '';
        $this->editingPinFile = null;
        $this->editingPinIndex = null;
        $this->editingRegionIndex = null;
        $this->locPinName = '';
        $this->locRegionPins = [];
        $this->editingStagedPinIndex = null;
        $this->locTargetServerFile = $this->defaultTargetServerFile();

        if (!$this->modMapsScanned && !$this->nodeUnreachable && count($this->workshopIds) <= 12) {
            $this->scanForModdedMaps($service, false);
        }

        if ($this->locationActionType === 'custom_coords' || $this->locationActionType === 'forced_spawn') {
            $this->locationPresetChoice = 'custom';
            $this->locDisplayName = '';
            $this->locTileX = '';
            $this->locTileY = '';
            $this->locTileZ = 0;
        } else {
            $this->updatedLocationActionType();
        }

        $this->showLocationModal = true;
    }

    public function editSpawnPoint(string $serverFile, int $index): void
    {
        $service = app(ZomboidConfigService::class);
        $safeFile = $service->sanitizeServerLuaFilename($serverFile);
        $fileKey = isset($this->serverSpawnFiles[$serverFile][$index]) ? $serverFile : $safeFile;
        $pin = $this->serverSpawnFiles[$fileKey][$index] ?? null;

        if (!is_array($pin)) {
            return;
        }

        $tileX = $this->clampCoord(((int) ($pin['worldX'] ?? 0)) * 300 + ((int) ($pin['posX'] ?? 0)));
        $tileY = $this->clampCoord(((int) ($pin['worldY'] ?? 0)) * 300 + ((int) ($pin['posY'] ?? 0)));

        $this->locationActionType = 'custom_coords';
        $this->locationPresetSearch = '';
        $this->locationPresetChoice = 'custom';
        $this->locDisplayName = (string) ($pin['name'] ?? '');
        $this->locProfession = (string) ($pin['profession'] ?? 'unemployed');
        $this->locTileX = $tileX;
        $this->locTileY = $tileY;
        $this->locTileZ = $this->clampCoord((int) ($pin['posZ'] ?? 0), 15);
        $this->locTargetServerFile = $fileKey;
        $this->editingPinFile = $fileKey;
        $this->editingPinIndex = $index;
        $this->editingRegionIndex = null;
        $this->showLocationModal = true;

        $this->dispatch('pz-map-jump', x: $tileX, y: $tileY);
    }

    public function openPinForRegion(string $serverFile): void
    {
        $this->openLocationModal('custom_coords');
        $this->locTargetServerFile = app(ZomboidConfigService::class)->sanitizeServerLuaFilename($serverFile);
    }

    public function editSpawnRegion(int $index): void
    {
        $reg = $this->spawnRegions[$index] ?? null;
        if (!is_array($reg)) {
            return;
        }

        $this->editingPinFile = null;
        $this->editingPinIndex = null;
        $this->editingRegionIndex = $index;
        $this->locationActionType = 'spawn_region';
        $this->locationPresetSearch = '';
        $this->locationPresetChoice = 'custom';
        $this->locDisplayName = (string) ($reg['name'] ?? '');
        $this->locSourceType = (($reg['type'] ?? 'file') === 'serverfile') ? 'serverfile' : 'file';
        $this->locLuaPath = (string) ($reg['path'] ?? '');
        $this->locMapFolder = '';
        if ($this->locSourceType === 'file' && preg_match('#^media/maps/([^/]+)/spawnpoints\.lua$#i', $this->locLuaPath, $m)) {
            $this->locMapFolder = $m[1];
        }
        $this->locAlsoAddMapFolder = false;
        $this->locTileX = '';
        $this->locTileY = '';
        $this->locTileZ = 0;
        $this->locPinName = '';
        $this->editingStagedPinIndex = null;
        $this->locRegionPins = [];

        if ($this->locSourceType === 'serverfile' && trim($this->locLuaPath) !== '') {
            $safeFile = app(ZomboidConfigService::class)->sanitizeServerLuaFilename($this->locLuaPath);
            $this->locRegionPins = array_values($this->serverSpawnFiles[$safeFile] ?? []);
            if (!empty($this->locRegionPins)) {
                $first = $this->locRegionPins[0];
                $fx = $this->clampCoord(((int) ($first['worldX'] ?? 0)) * 300 + ((int) ($first['posX'] ?? 0)));
                $fy = $this->clampCoord(((int) ($first['worldY'] ?? 0)) * 300 + ((int) ($first['posY'] ?? 0)));
                $this->dispatch('pz-map-jump', x: $fx, y: $fy);
            }
        }

        $this->showLocationModal = true;
    }

    public function addPinToStagingRegion(): void
    {
        if (trim((string) $this->locTileX) === '' || trim((string) $this->locTileY) === '') {
            Notification::make()->title('Enter or Lock X and Y coordinates first.')->danger()->send();
            return;
        }

        $x = $this->clampCoord($this->locTileX);
        $y = $this->clampCoord($this->locTileY);
        $z = $this->clampCoord($this->locTileZ, 15);
        $pin = [
            'name' => trim($this->locPinName),
            'profession' => $this->locProfession !== '' ? $this->locProfession : 'unemployed',
            'worldX' => intdiv($x, 300),
            'worldY' => intdiv($y, 300),
            'posX' => $x % 300,
            'posY' => $y % 300,
            'posZ' => $z,
        ];

        if ($this->editingStagedPinIndex !== null && isset($this->locRegionPins[$this->editingStagedPinIndex])) {
            $this->locRegionPins[$this->editingStagedPinIndex] = $pin;
        } else {
            $this->locRegionPins[] = $pin;
        }

        $this->locTileX = '';
        $this->locTileY = '';
        $this->locTileZ = 0;
        $this->locPinName = '';
        $this->editingStagedPinIndex = null;
        $this->dispatch('pz-unlock-coords');
    }

    public function editStagedRegionPin(int $index): void
    {
        $pin = $this->locRegionPins[$index] ?? null;
        if (!is_array($pin)) {
            return;
        }

        $tileX = $this->clampCoord(((int) ($pin['worldX'] ?? 0)) * 300 + ((int) ($pin['posX'] ?? 0)));
        $tileY = $this->clampCoord(((int) ($pin['worldY'] ?? 0)) * 300 + ((int) ($pin['posY'] ?? 0)));

        $this->locTileX = $tileX;
        $this->locTileY = $tileY;
        $this->locTileZ = $this->clampCoord((int) ($pin['posZ'] ?? 0), 15);
        $this->locProfession = (string) ($pin['profession'] ?? 'unemployed');
        $this->locPinName = (string) ($pin['name'] ?? '');
        $this->editingStagedPinIndex = $index;

        $this->dispatch('pz-map-jump', x: $tileX, y: $tileY);
    }

    public function removeStagedRegionPin(int $index): void
    {
        unset($this->locRegionPins[$index]);
        $this->locRegionPins = array_values($this->locRegionPins);
        if ($this->editingStagedPinIndex === $index) {
            $this->editingStagedPinIndex = null;
            $this->locTileX = '';
            $this->locTileY = '';
            $this->locTileZ = 0;
            $this->locPinName = '';
        } elseif ($this->editingStagedPinIndex !== null && $this->editingStagedPinIndex > $index) {
            $this->editingStagedPinIndex--;
        }
    }

    /**
     * Normalized map of serverfile => ['pins' => array, 'label' => string, 'disabled' => bool]
     * so custom spawnpoints always display in both Easy and Expert modes.
     *
     * @return array<string, array{pins: array<int, array<string, mixed>>, label: string, disabled: bool}>
     */
    public function getVisibleSpawnFilesProperty(): array
    {
        $service = app(ZomboidConfigService::class);
        $files = [];
        $pinKey = static fn(array $p): string => implode('|', [
            (string) ($p['profession'] ?? 'unemployed'),
            (int) ($p['worldX'] ?? 0),
            (int) ($p['worldY'] ?? 0),
            (int) ($p['posX'] ?? 0),
            (int) ($p['posY'] ?? 0),
            (int) ($p['posZ'] ?? 0),
        ]);

        foreach ($this->serverSpawnFiles as $rawFile => $pins) {
            if (!is_array($pins)) {
                continue;
            }
            $safe = $service->sanitizeServerLuaFilename((string) $rawFile);
            if (!isset($files[$safe])) {
                $files[$safe] = ['pins' => [], 'label' => '', 'disabled' => false, '_seen' => []];
            }
            foreach ($pins as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $k = $pinKey($p);
                if (!isset($files[$safe]['_seen'][$k])) {
                    $files[$safe]['_seen'][$k] = true;
                    $files[$safe]['pins'][] = $p;
                }
            }
        }

        $registered = [];
        foreach ($this->spawnRegions as $reg) {
            if (($reg['type'] ?? '') !== 'serverfile') {
                continue;
            }
            $rawPath = trim((string) ($reg['path'] ?? ''));
            if ($rawPath === '') {
                continue;
            }
            $safe = $service->sanitizeServerLuaFilename($rawPath);
            $registered[$safe] = true;
            if (!isset($files[$safe])) {
                $files[$safe] = ['pins' => [], 'label' => '', 'disabled' => false, '_seen' => []];
            }
            $regName = trim((string) ($reg['name'] ?? ''));
            if ($regName !== '' && $files[$safe]['label'] === '') {
                $files[$safe]['label'] = $regName;
            }
            $files[$safe]['disabled'] = (($reg['enabled'] ?? true) === false);
        }

        $primary = $this->primarySpawnPointsFile();
        $filtered = [];
        foreach ($files as $f => $entry) {
            unset($entry['_seen']);
            if (!empty($entry['pins']) || isset($registered[$f])) {
                $filtered[$f] = $entry;
            }
        }
        if (isset($filtered[$primary])) {
            $primaryEntry = $filtered[$primary];
            unset($filtered[$primary]);
            return [$primary => $primaryEntry] + $filtered;
        }

        return $filtered;
    }

    /**
     * Deduplicated cross-save list of custom spawnpoints (shown underneath Custom Spawn Regions).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getVisibleSpawnPointsProperty(): array
    {
        $items = [];
        $seen = [];
        foreach ($this->getVisibleSpawnFilesProperty() as $serverFile => $entry) {
            foreach ($entry['pins'] ?? [] as $idx => $pt) {
                $tileX = ((int) ($pt['worldX'] ?? 0)) * 300 + ((int) ($pt['posX'] ?? 0));
                $tileY = ((int) ($pt['worldY'] ?? 0)) * 300 + ((int) ($pt['posY'] ?? 0));
                $tileZ = (int) ($pt['posZ'] ?? 0);
                $rawName = trim((string) ($pt['name'] ?? ''));
                $prof = (string) ($pt['profession'] ?? 'unemployed');
                $dedupKey = "{$prof}|{$tileX}|{$tileY}|{$tileZ}";
                if (isset($seen[$dedupKey])) {
                    continue;
                }
                $seen[$dedupKey] = true;
                $items[] = [
                    'file' => $serverFile,
                    'index' => $idx,
                    'label' => $rawName !== '' ? $rawName : (ucfirst($prof) . " ({$tileX}, {$tileY}, {$tileZ})"),
                    'enabled' => ($pt['enabled'] ?? true) !== false,
                    'tileX' => $tileX,
                    'tileY' => $tileY,
                    'tileZ' => $tileZ,
                    'profession' => $prof,
                    'regionLabel' => (string) ($entry['label'] ?? ''),
                ];
            }
        }

        return $items;
    }

    /**
     * @return array<int, string>
     */
    public function getServerSpawnFileOptionsProperty(): array
    {
        $service = app(ZomboidConfigService::class);
        $files = [$this->primarySpawnPointsFile()];

        foreach ($this->spawnRegions as $reg) {
            if (($reg['type'] ?? '') === 'serverfile' && trim((string) ($reg['path'] ?? '')) !== '') {
                $files[] = $service->sanitizeServerLuaFilename((string) $reg['path']);
            }
        }

        foreach (array_keys($this->serverSpawnFiles) as $file) {
            if (trim((string) $file) !== '') {
                $files[] = $service->sanitizeServerLuaFilename((string) $file);
            }
        }

        return array_values(array_unique($files));
    }

    public function closeLocationModal(): void
    {
        $this->showLocationModal = false;
        $this->editingPinFile = null;
        $this->editingPinIndex = null;
        $this->editingRegionIndex = null;
        $this->locPinName = '';
        $this->locRegionPins = [];
        $this->editingStagedPinIndex = null;
    }

    public function updatedLocationActionType(): void
    {
        if ($this->locationActionType !== 'custom_coords') {
            $this->editingPinFile = null;
            $this->editingPinIndex = null;
        }
        if ($this->locationActionType !== 'spawn_region') {
            $this->editingRegionIndex = null;
            $this->locPinName = '';
            $this->locRegionPins = [];
            $this->editingStagedPinIndex = null;
        }

        if ($this->locationActionType === 'mod_map' && !empty($this->detectedModMaps)) {
            $first = $this->detectedModMaps[0];
            $this->locationPresetChoice = 'mod:' . $first['folder'];
            $this->updatedLocationPresetChoice();
        } elseif ($this->locationActionType === 'spawn_region') {
            if ($this->editingRegionIndex === null) {
                $this->locationPresetChoice = 'custom';
                $this->locSourceType = 'serverfile';
                $this->locDisplayName = '';
                $this->locMapFolder = '';
                $this->locLuaPath = '';
                $this->locAlsoAddMapFolder = false;
                $this->locTileX = '';
                $this->locTileY = '';
                $this->locTileZ = 0;
                $this->locPinName = '';
                $this->locRegionPins = [];
                $this->editingStagedPinIndex = null;
            }
        } else {
            $this->locationPresetChoice = 'custom';
            if ($this->editingPinFile === null) {
                $this->locDisplayName = '';
            }
        }
    }

    /**
     * Parse coordinates pasted from projectzomboidmap.com (#XxYxZoom, #XxYxZoomxFloor, or ?XxY) or raw "X, Y, Z" input,
     * and keep the formatted webpage map link in $pasteCoordsInput (the box on top of the map).
     */
    public function applyPastedCoordinates(?string $rawInput = null, bool $silent = false): void
    {
        $raw = trim((string) ($rawInput ?? $this->pasteCoordsInput));
        if ($raw === '') {
            return;
        }

        $x = null;
        $y = null;
        $z = null;
        $zoom = 5;

        // Match #8455x11738x5 or #6324x5568x275x3 or ?8455x11738
        if (preg_match('/[#?](\d{2,5})x(\d{2,5})(?:x(\d+(?:\.\d+)?))?(?:x(-?\d{1,2}))?/i', $raw, $m)) {
            $x = (int) $m[1];
            $y = (int) $m[2];
            if (isset($m[3]) && $m[3] !== '') {
                $zoom = max(1, (int) round((float) $m[3]));
            }
            if (isset($m[4]) && $m[4] !== '') {
                $z = max(0, (int) $m[4]);
            }
        } elseif (preg_match('/\b(\d{2,5})\s*[xX,;\s]\s*(\d{2,5})(?:\s*[xX,;\s]\s*(\d{1,2}))?\b/', $raw, $m)) {
            $x = (int) $m[1];
            $y = (int) $m[2];
            if (isset($m[3]) && $m[3] !== '') {
                $z = (int) $m[3];
            }
        }

        if ($x === null || $y === null) {
            if (!$silent) {
                Notification::make()
                    ->title('Could not parse coordinates')
                    ->body('Paste a link like https://projectzomboidmap.com/#8455x11738x5 or coordinates like 8455, 11738.')
                    ->warning()
                    ->send();
            }
            return;
        }

        $this->locTileX = $this->clampCoord($x);
        $this->locTileY = $this->clampCoord($y);
        if ($z !== null) {
            $this->locTileZ = $this->clampCoord($z, 15);
        }

        // Keep the canonical webpage map URL in the box on top
        $this->pasteCoordsInput = $this->formatWebMapUrl((int) $this->locTileX, (int) $this->locTileY, $zoom);

        $this->locationPresetChoice = 'custom';
        $label = "Custom Pin ({$this->locTileX}, {$this->locTileY})";
        if ($this->locationActionType === 'spawn_region') {
            $this->locPinName = $label;
        } else {
            $this->locDisplayName = $label;
            if (!in_array($this->locationActionType, ['custom_coords', 'forced_spawn'], true)) {
                $this->locationActionType = 'custom_coords';
            }
        }
        $this->dispatch('pz-map-jump', x: (int) $this->locTileX, y: (int) $this->locTileY);

        if (!$silent) {
            Notification::make()
                ->title("Synced coordinates: {$this->locTileX}, {$this->locTileY}")
                ->body('Cell ' . intdiv((int) $this->locTileX, 300) . ',' . intdiv((int) $this->locTileY, 300) . ' · Tile ' . ((int) $this->locTileX % 300) . ',' . ((int) $this->locTileY % 300))
                ->success()
                ->send();
        }
    }

    public function formatWebMapUrl(int $x, int $y, int $zoom = 5): string
    {
        if ($this->liveMapProvider === 'b42map') {
            return "https://b42map.com/?{$x}x{$y}";
        }
        if ($this->liveMapProvider === 'custom' && trim($this->customLiveMapBaseUrl) !== '') {
            $base = rtrim(trim($this->customLiveMapBaseUrl), '/');
            return "{$base}/#{$x}x{$y}x{$zoom}";
        }
        return "https://projectzomboidmap.com/#{$x}x{$y}x{$zoom}";
    }

    public function selectMapCoordinates(int $x, int $y, string $suggestedName = '', ?int $z = null): void
    {
        $this->locTileX = $this->clampCoord($x);
        $this->locTileY = $this->clampCoord($y);
        if ($z !== null) {
            $this->locTileZ = $this->clampCoord($z, 15);
        }

        // Automatically switch preset to Custom Pin and populate Display Name or Pin Label & coordinates
        $this->locationPresetChoice = 'custom';
        $resolvedName = trim($suggestedName) !== ''
            ? trim($suggestedName)
            : "Custom Pin ({$this->locTileX}, {$this->locTileY})";

        if ($this->locationActionType === 'spawn_region') {
            $this->locPinName = $resolvedName;
        } else {
            $this->locDisplayName = $resolvedName;
            if (!in_array($this->locationActionType, ['custom_coords', 'forced_spawn'], true)) {
                $this->locationActionType = 'custom_coords';
            }
        }

        $this->pasteCoordsInput = "{$this->locTileX}, {$this->locTileY}";
    }

    public function updatedLocationPresetChoice(): void
    {
        $choice = $this->locationPresetChoice;

        if (str_starts_with($choice, 'mod:')) {
            $folder = substr($choice, 4);
            $title = $folder;
            foreach ($this->detectedModMaps as $m) {
                if (($m['folder'] ?? '') === $folder) {
                    $title = (string) ($m['title'] ?? $folder);
                    break;
                }
            }
            $this->locMapFolder = $folder;
            $this->locDisplayName = $title;
            $this->locSourceType = 'file';
            $this->locLuaPath = "media/maps/{$folder}/spawnpoints.lua";
            $this->locAlsoAddMapFolder = true;
            if ($this->locationActionType !== 'mod_map' && $this->locationActionType !== 'spawn_region') {
                $this->locationActionType = 'mod_map';
            }
            return;
        }

        if (str_starts_with($choice, 'town:')) {
            $town = substr($choice, 5);
            $this->locMapFolder = $town;
            $this->locDisplayName = $town;
            $this->locSourceType = 'file';
            $this->locLuaPath = "media/maps/{$town}/spawnpoints.lua";
            $this->locAlsoAddMapFolder = false;

            foreach (app(ZomboidConfigService::class)->getLocationPresets() as $p) {
                if (($p['id'] ?? '') === $choice) {
                    $this->locTileX = $this->clampCoord((int) $p['x']);
                    $this->locTileY = $this->clampCoord((int) $p['y']);
                    $this->locTileZ = $this->clampCoord((int) $p['z'], 15);
                    break;
                }
            }

            if ($this->locationActionType !== 'spawn_region') {
                $this->locationActionType = 'spawn_region';
            }
            $this->dispatch('pz-map-jump', x: (int) $this->locTileX, y: (int) $this->locTileY);
            return;
        }

        if (str_starts_with($choice, 'coord:')) {
            $parts = explode(':', $choice, 3);
            $xyz = explode(',', $parts[1] ?? '8130,11735,0');
            $label = $parts[2] ?? 'Custom Location';
            $this->locTileX = $this->clampCoord((int) ($xyz[0] ?? 8130));
            $this->locTileY = $this->clampCoord((int) ($xyz[1] ?? 11735));
            $this->locTileZ = $this->clampCoord((int) ($xyz[2] ?? 0), 15);
            if (!in_array($this->locationActionType, ['forced_spawn', 'custom_coords', 'spawn_region'], true)) {
                $this->locationActionType = 'custom_coords';
            }
            if ($this->locationActionType === 'spawn_region') {
                $this->locPinName = $label;
            } else {
                $this->locDisplayName = $label;
                $this->locSourceType = 'serverfile';
                $this->locLuaPath = $this->primarySpawnPointsFile();
            }
            $this->dispatch('pz-map-jump', x: (int) $this->locTileX, y: (int) $this->locTileY);
            return;
        }

        if ($choice === 'custom') {
            $this->locMapFolder = '';
            if ($this->locationActionType === 'spawn_region' && $this->editingRegionIndex === null) {
                $this->locSourceType = 'serverfile';
                $this->locLuaPath = '';
            }
        } else {
            $this->pasteCoordsInput = $this->formatWebMapUrl((int) $this->locTileX, (int) $this->locTileY, 5);
        }
    }

    public function applyLocationModalAction(ZomboidConfigService $service, bool $closeAfter = true): void
    {
        $action = $this->locationActionType;

        if ($action === 'forced_spawn') {
            if (trim((string) $this->locTileX) === '' || trim((string) $this->locTileY) === '') {
                Notification::make()->title('Enter or Lock X and Y coordinates first.')->danger()->send();
                return;
            }
            $x = $this->clampCoord($this->locTileX);
            $y = $this->clampCoord($this->locTileY);
            $z = $this->clampCoord($this->locTileZ, 15);
            $this->locTileX = $x;
            $this->locTileY = $y;
            $this->locTileZ = $z;

            $coords = "{$x},{$y},{$z}";
            $this->iniData['SpawnPoint'] = $coords;
            if ($closeAfter) {
                $this->showLocationModal = false;
            }

            Notification::make()
                ->title("Set forced SpawnPoint={$coords}")
                ->body('All new players will spawn at these exact coordinates once saved.')
                ->success()
                ->send();
            return;
        }

        if ($action === 'custom_coords') {
            if (trim((string) $this->locTileX) === '' || trim((string) $this->locTileY) === '') {
                Notification::make()->title('Enter or Lock X and Y coordinates first.')->danger()->send();
                return;
            }
            $x = $this->clampCoord($this->locTileX);
            $y = $this->clampCoord($this->locTileY);
            $z = $this->clampCoord($this->locTileZ, 15);
            $this->locTileX = $x;
            $this->locTileY = $y;
            $this->locTileZ = $z;

            $worldX = intdiv($x, 300);
            $worldY = intdiv($y, 300);
            $posX = $x % 300;
            $posY = $y % 300;

            $targetFile = trim($this->locTargetServerFile) !== ''
                ? $service->sanitizeServerLuaFilename($this->locTargetServerFile)
                : $this->primarySpawnPointsFile();

            $pin = [
                'name' => trim($this->locDisplayName),
                'profession' => $this->locProfession !== '' ? $this->locProfession : 'unemployed',
                'worldX' => $worldX,
                'worldY' => $worldY,
                'posX' => $posX,
                'posY' => $posY,
                'posZ' => $z,
                'enabled' => true,
            ];

            if ($this->editingPinFile !== null && $this->editingPinIndex !== null) {
                if ($targetFile === $this->editingPinFile && isset($this->serverSpawnFiles[$targetFile][$this->editingPinIndex])) {
                    $pin['enabled'] = ($this->serverSpawnFiles[$targetFile][$this->editingPinIndex]['enabled'] ?? true) !== false;
                    $this->serverSpawnFiles[$targetFile][$this->editingPinIndex] = $pin;
                } else {
                    if (isset($this->serverSpawnFiles[$this->editingPinFile][$this->editingPinIndex])) {
                        unset($this->serverSpawnFiles[$this->editingPinFile][$this->editingPinIndex]);
                        $this->serverSpawnFiles[$this->editingPinFile] = array_values($this->serverSpawnFiles[$this->editingPinFile]);
                    }
                    $this->serverSpawnFiles[$targetFile][] = $pin;
                }
                $verb = 'Updated';
            } else {
                $this->serverSpawnFiles[$targetFile][] = $pin;
                $verb = 'Added';
            }

            $this->syncPrimarySpawnPoints();

            $alreadyRegistered = false;
            foreach ($this->spawnRegions as $reg) {
                if (($reg['type'] ?? '') === 'serverfile' && $service->sanitizeServerLuaFilename((string) ($reg['path'] ?? '')) === $targetFile) {
                    $alreadyRegistered = true;
                    break;
                }
            }
            if (!$alreadyRegistered) {
                $this->spawnRegions[] = [
                    'name' => 'Custom Server Spawns',
                    'type' => 'serverfile',
                    'path' => $targetFile,
                ];
            }

            $this->editingPinFile = null;
            $this->editingPinIndex = null;
            $this->persistSharedCustomSpawns($service);
            if ($closeAfter) {
                $this->showLocationModal = false;
            }
            Notification::make()
                ->title("{$verb} {$pin['profession']} spawnpoint ({$x}, {$y})")
                ->body("Saved to {$targetFile} (cell {$worldX},{$worldY} @ {$posX},{$posY}).")
                ->success()
                ->send();
            return;
        }

        if ($action === 'mod_map') {
            $folder = trim($this->locMapFolder);
            if ($folder === '') {
                Notification::make()->title('Enter or select a map folder name.')->danger()->send();
                return;
            }
            $this->applyDetectedModMap($folder, trim($this->locDisplayName), $this->locAlsoAddMapFolder);
            if ($closeAfter) {
                $this->showLocationModal = false;
            }
            return;
        }

        // Default: 'spawn_region'
        $name = trim($this->locDisplayName);
        $type = $this->locSourceType === 'serverfile' ? 'serverfile' : 'file';
        $path = trim($this->locLuaPath);

        $stagedPins = array_values($this->locRegionPins);
        $hasPendingCoords = trim((string) $this->locTileX) !== '' && trim((string) $this->locTileY) !== '';
        if ($type === 'serverfile' && $hasPendingCoords) {
            $px = $this->clampCoord($this->locTileX);
            $py = $this->clampCoord($this->locTileY);
            $pz = $this->clampCoord($this->locTileZ, 15);
            $extraPin = [
                'name' => trim($this->locPinName),
                'profession' => $this->locProfession !== '' ? $this->locProfession : 'unemployed',
                'worldX' => intdiv($px, 300),
                'worldY' => intdiv($py, 300),
                'posX' => $px % 300,
                'posY' => $py % 300,
                'posZ' => $pz,
            ];
            if ($this->editingStagedPinIndex !== null && isset($stagedPins[$this->editingStagedPinIndex])) {
                $stagedPins[$this->editingStagedPinIndex] = $extraPin;
            } else {
                $stagedPins[] = $extraPin;
            }
        }

        if ($type === 'serverfile') {
            if ($name === '') {
                $firstPinName = trim((string) ($stagedPins[0]['name'] ?? ''));
                if ($firstPinName !== '') {
                    $name = $firstPinName;
                } elseif ($path !== '') {
                    $name = pathinfo($path, PATHINFO_FILENAME);
                } elseif ($hasPendingCoords) {
                    $name = 'Custom Spawns (' . $this->clampCoord($this->locTileX) . ', ' . $this->clampCoord($this->locTileY) . ')';
                } elseif (!empty($stagedPins)) {
                    $name = 'Custom Server Spawns';
                } else {
                    Notification::make()->title('Enter a Display Name or add coordinates for the spawn region.')->danger()->send();
                    return;
                }
            }
            if ($path === '') {
                $slug = trim(preg_replace('/[^A-Za-z0-9_-]+/', '_', strtolower($name)) ?? '', '_-');
                $path = $slug !== '' ? "custom_{$slug}_spawnpoints.lua" : 'custom_spawnpoints.lua';
            }
            $path = $service->sanitizeServerLuaFilename($path);
            $this->locLuaPath = $path;
        } else {
            if ($path === '' && trim($this->locMapFolder) !== '') {
                $path = 'media/maps/' . trim($this->locMapFolder) . '/spawnpoints.lua';
            }
            if ($name === '' || $path === '') {
                Notification::make()->title('Enter both a Display Name and Lua File Path.')->danger()->send();
                return;
            }
        }

        if ($this->editingRegionIndex !== null && isset($this->spawnRegions[$this->editingRegionIndex])) {
            $oldReg = $this->spawnRegions[$this->editingRegionIndex];
            $oldType = ($oldReg['type'] ?? 'file') === 'serverfile' ? 'serverfile' : 'file';
            $oldPath = (string) ($oldReg['path'] ?? '');

            $this->spawnRegions[$this->editingRegionIndex] = [
                'name' => $name,
                'type' => $type,
                'path' => $path,
                'enabled' => $oldReg['enabled'] ?? true,
            ];

            if ($type === 'serverfile') {
                if ($oldType === 'serverfile') {
                    $oldSafe = $service->sanitizeServerLuaFilename($oldPath);
                    if ($oldSafe !== $path) {
                        $usedElsewhere = false;
                        foreach ($this->spawnRegions as $idx => $r) {
                            if ($idx !== $this->editingRegionIndex
                                && ($r['type'] ?? '') === 'serverfile'
                                && $service->sanitizeServerLuaFilename((string) ($r['path'] ?? '')) === $oldSafe) {
                                $usedElsewhere = true;
                                break;
                            }
                        }
                        if (!$usedElsewhere && array_key_exists($oldSafe, $this->serverSpawnFiles)) {
                            unset($this->serverSpawnFiles[$oldSafe]);
                        }
                    }
                }
                $this->serverSpawnFiles[$path] = $stagedPins;
                $this->syncPrimarySpawnPoints();
            }
            $verb = 'Updated';
        } else {
            $existingIdx = null;
            if ($type === 'serverfile') {
                foreach ($this->spawnRegions as $idx => $r) {
                    if (($r['type'] ?? '') === 'serverfile' && $service->sanitizeServerLuaFilename((string) ($r['path'] ?? '')) === $path) {
                        $existingIdx = $idx;
                        break;
                    }
                }
            }

            if ($existingIdx !== null) {
                $this->spawnRegions[$existingIdx]['name'] = $name;
                $this->spawnRegions[$existingIdx]['path'] = $path;
                $verb = 'Updated';
            } else {
                $this->spawnRegions[] = [
                    'name' => $name,
                    'type' => $type,
                    'path' => $path,
                    'enabled' => true,
                ];
                $verb = 'Added';
            }

            if ($type === 'serverfile') {
                $this->serverSpawnFiles[$path] = array_values(array_merge($this->serverSpawnFiles[$path] ?? [], $stagedPins));
                $this->syncPrimarySpawnPoints();
            }
        }

        if ($this->locAlsoAddMapFolder && $type === 'file' && trim($this->locMapFolder) !== '') {
            $folder = trim($this->locMapFolder);
            if (!in_array($folder, $this->mapList, true)) {
                $muldraughIdx = array_search('Muldraugh, KY', $this->mapList, true);
                if ($muldraughIdx !== false) {
                    array_splice($this->mapList, $muldraughIdx, 0, [$folder]);
                } else {
                    $this->mapList[] = $folder;
                }
                $this->modsModified = true;
                $this->syncListsToIni();
            }
        }

        $this->editingRegionIndex = null;
        $this->locPinName = '';
        $this->locRegionPins = [];
        $this->editingStagedPinIndex = null;
        $this->persistSharedCustomSpawns($service);
        $this->dispatch('pz-unlock-coords');
        if ($closeAfter) {
            $this->showLocationModal = false;
        }
        Notification::make()
            ->title("{$verb} spawn region: {$name}")
            ->success()
            ->send();
    }

    public function toggleSandboxBool(string $path): void
    {
        if ($path === '') {
            return;
        }
        $curr = (bool) data_get($this->sandboxData, $path);
        data_set($this->sandboxData, $path, !$curr);
    }

    public function clearForcedSpawnPoint(): void
    {
        $this->iniData['SpawnPoint'] = '0,0,0';
        Notification::make()
            ->title('Cleared forced SpawnPoint (0,0,0)')
            ->body('Players will now choose from your configured Spawn Regions on character creation.')
            ->info()
            ->send();
    }

    /**
     * Filtered location presets (combining auto-detected modded maps + B42 towns + landmarks).
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function getFilteredLocationPresetsProperty(): array
    {
        $q = strtolower(trim($this->locationPresetSearch));
        $grouped = [];

        foreach ($this->detectedModMaps as $mMap) {
            $label = "{$mMap['title']} ({$mMap['folder']})";
            if ($q === '' || str_contains(strtolower($label . ' modded map'), $q)) {
                $grouped['Auto-Detected Modded Maps'][] = [
                    'id' => 'mod:' . $mMap['folder'],
                    'label' => $label,
                    'x' => 10500,
                    'y' => 9500,
                ];
            }
        }

        foreach (app(ZomboidConfigService::class)->getLocationPresets() as $preset) {
            $haystack = strtolower($preset['name'] . ' ' . $preset['town'] . ' ' . $preset['category'] . ' ' . $preset['x'] . ',' . $preset['y']);
            if ($q === '' || str_contains($haystack, $q)) {
                $grouped[$preset['category']][] = [
                    'id' => $preset['id'],
                    'label' => $preset['kind'] === 'coord'
                        ? "{$preset['name']} ({$preset['x']}, {$preset['y']})"
                        : $preset['name'],
                    'x' => $preset['x'],
                    'y' => $preset['y'],
                ];
            }
        }

        return $grouped;
    }

    // --- Quick Presets & Promotion ---

    public function createPresetSaveQuick(ZomboidConfigService $service, string $preset = 'default'): void
    {
        $targetName = $preset === 'goobers' ? 'Goobers' : $this->eggServerName;
        if (in_array($targetName, $this->availableSaves, true)) {
            $targetName = $preset === 'goobers' ? 'Goobers' : 'default_b42';
        }

        try {
            $server = $this->getServer();
            $created = $service->createSave($server, $targetName, null, $this->serverConfigDir, $preset);

            $this->availableSaves = $service->listSaves($server, $this->serverConfigDir);
            $this->selectedSave = $created;
            $this->loadSelectedSave($service);

            Notification::make()
                ->title("Created {$created} (" . ucfirst($preset) . ' preset)')
                ->body("Generated {$created}.ini, {$created}_SandboxVars.lua, {$created}_spawnregions.lua, and {$created}_spawnpoints.lua in {$this->serverConfigDir}/")
                ->success()
                ->send();
        } catch (Throwable $e) {
            Notification::make()
                ->title('Failed to create preset save')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function promoteToActiveSave(ZomboidConfigService $service): void
    {
        if ($this->selectedSave === '' || $this->selectedSave === $this->eggServerName) {
            return;
        }

        try {
            $this->syncListsToIni();
            $server = $this->getServer();
            $this->syncPrimarySpawnPoints();
            $service->saveAllConfigs(
                $server,
                $this->eggServerName,
                $this->iniData,
                $this->sandboxData,
                $this->spawnRegions,
                $this->customSandboxTypes,
                $this->serverConfigDir,
                true,
                $this->spawnPoints,
                $this->serverSpawnFiles
            );

            $this->availableSaves = $service->listSaves($server, $this->serverConfigDir);
            $this->selectedSave = $this->eggServerName;
            $this->loadSelectedSave($service);

            Notification::make()
                ->title("Applied configuration to active boot save ({$this->eggServerName}.ini)")
                ->body('Restart the server to load the updated active save.')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Notification::make()
                ->title('Failed to apply to active save')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function applySandboxPreset(ZomboidConfigService $service, ZomboidLuaSerializer $serializer): void
    {
        if ($this->selectedPreset === '') {
            return;
        }

        if (str_starts_with($this->selectedPreset, 'custom:')) {
            $presetName = substr($this->selectedPreset, 7);
            $loaded = $service->loadSandboxPreset($this->getServer(), $presetName, $this->serverConfigDir);
            if (empty($loaded)) {
                Notification::make()
                    ->title("Preset not found: {$presetName}")
                    ->danger()
                    ->send();
                return;
            }
            $this->sandboxData = $loaded;
            $label = $presetName;
        } else {
            $this->sandboxData = $service->applyB42Preset($this->sandboxData, $this->selectedPreset);
            $label = ucfirst($this->selectedPreset);
        }

        $this->captureCustomSandboxTypes();
        $this->activeSandboxModTab = '';
        $this->rawSandboxContent = $serializer->serializeSandboxVars($this->sandboxData);

        Notification::make()
            ->title("Applied Sandbox preset: {$label}")
            ->body('Click Save to write changes to the server.')
            ->info()
            ->send();
    }

    public function saveCurrentAsSandboxPreset(ZomboidConfigService $service, ZomboidLuaSerializer $serializer): void
    {
        $name = trim($this->newSandboxPresetName);
        if ($name === '') {
            Notification::make()->title('Enter a preset name first.')->danger()->send();
            return;
        }

        try {
            if ($this->rawSandboxMode) {
                $parsed = $serializer->parseSandboxVars($this->rawSandboxContent);
                if (!empty($parsed)) {
                    $this->sandboxData = $service->normalizeSandboxTypes($parsed);
                    $this->captureCustomSandboxTypes();
                }
            }

            $server = $this->getServer();
            $savedName = $service->saveSandboxPreset(
                $server,
                $name,
                $this->sandboxData,
                $this->customSandboxTypes,
                $this->serverConfigDir
            );

            $this->customSandboxPresets = $service->listSandboxPresets($server, $this->serverConfigDir);
            $this->selectedPreset = "custom:{$savedName}";
            $this->newSandboxPresetName = '';

            Notification::make()
                ->title("Saved SandboxVars preset: {$savedName}")
                ->success()
                ->send();
        } catch (Throwable $e) {
            Notification::make()
                ->title('Failed to save SandboxVars preset')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function deleteSelectedSandboxPreset(ZomboidConfigService $service): void
    {
        if (!str_starts_with($this->selectedPreset, 'custom:')) {
            return;
        }

        $presetName = substr($this->selectedPreset, 7);
        try {
            $server = $this->getServer();
            $service->deleteSandboxPreset($server, $presetName, $this->serverConfigDir);
            $this->customSandboxPresets = $service->listSandboxPresets($server, $this->serverConfigDir);
            $this->selectedPreset = '';

            Notification::make()
                ->title("Deleted SandboxVars preset: {$presetName}")
                ->info()
                ->send();
        } catch (Throwable $e) {
            Notification::make()
                ->title('Failed to delete preset')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function toggleRawIni(ZomboidConfigService $service): void
    {
        if (!$this->rawIniMode) {
            $this->syncListsToIni();
            $this->rawIniContent = $service->serializeIni($this->iniData, $this->rawIniContent);
            $this->rawIniMode = true;
        } else {
            $this->iniData = $service->parseIni($this->rawIniContent);
            $this->syncListsFromIni();
            $this->modsModified = true;
            $this->rawIniMode = false;
        }
    }

    public function toggleRawSandbox(ZomboidConfigService $service, ZomboidLuaSerializer $serializer): void
    {
        if (!$this->rawSandboxMode) {
            $normalized = $service->normalizeSandboxTypes($this->sandboxData, $this->customSandboxTypes);
            $this->rawSandboxContent = $serializer->serializeSandboxVars($normalized);
            $this->rawSandboxMode = true;
        } else {
            $parsed = $serializer->parseSandboxVars($this->rawSandboxContent);
            if (!empty($parsed)) {
                $this->sandboxData = $service->normalizeSandboxTypes($parsed);
                $this->captureCustomSandboxTypes();
            }
            $this->rawSandboxMode = false;
        }
    }

    public function toggleRawSpawn(ZomboidLuaSerializer $serializer): void
    {
        if (!$this->rawSpawnMode) {
            $this->rawSpawnContent = $serializer->serializeSpawnRegions($this->spawnRegions);
            $this->rawSpawnMode = true;
        } else {
            $this->spawnRegions = $serializer->parseSpawnRegions($this->rawSpawnContent);
            $service = app(ZomboidConfigService::class);
            foreach ($this->spawnRegions as $reg) {
                if (($reg['type'] ?? '') === 'serverfile' && trim((string) ($reg['path'] ?? '')) !== '') {
                    $safeFile = $service->sanitizeServerLuaFilename((string) $reg['path']);
                    if (!array_key_exists($safeFile, $this->serverSpawnFiles)) {
                        $this->serverSpawnFiles[$safeFile] = [];
                    }
                }
            }
            $this->rawSpawnMode = false;
        }
    }

    public function updatingRawSpawnPointsFile(string $newFile): void
    {
        if ($this->rawSpawnPointsMode && $this->rawSpawnPointsFile !== '' && $this->rawSpawnPointsFile !== $newFile) {
            $this->serverSpawnFiles[$this->rawSpawnPointsFile] = app(ZomboidLuaSerializer::class)->parseSpawnPoints($this->rawSpawnPointsContent);
            $this->syncPrimarySpawnPoints();
        }
    }

    public function updatedRawSpawnPointsFile(string $newFile): void
    {
        if ($this->rawSpawnPointsMode) {
            $this->rawSpawnPointsContent = app(ZomboidLuaSerializer::class)->serializeSpawnPoints($this->serverSpawnFiles[$newFile] ?? []);
        }
    }

    public function toggleRawSpawnPoints(ZomboidLuaSerializer $serializer): void
    {
        $target = $this->rawSpawnPointsFile !== '' ? $this->rawSpawnPointsFile : $this->primarySpawnPointsFile();
        $this->rawSpawnPointsFile = $target;

        if (!$this->rawSpawnPointsMode) {
            $this->rawSpawnPointsContent = $serializer->serializeSpawnPoints($this->serverSpawnFiles[$target] ?? []);
            $this->rawSpawnPointsMode = true;
        } else {
            $this->serverSpawnFiles[$target] = $serializer->parseSpawnPoints($this->rawSpawnPointsContent);
            $this->syncPrimarySpawnPoints();
            $this->rawSpawnPointsMode = false;
        }
    }

    // --- Mod, Workshop & Map List Actions ---

    public function addBulkMods(): void
    {
        $tokens = preg_split('/[;\r\n,]+/', $this->bulkModsInput) ?: [];
        foreach ($tokens as $token) {
            $clean = trim($token);
            if ($clean === '') {
                continue;
            }
            if ($this->b42BackslashPrefix && !str_starts_with($clean, '\\')) {
                $clean = '\\' . $clean;
            }
            if (!in_array($clean, $this->modIds, true)) {
                $this->modIds[] = $clean;
            }
        }
        $this->bulkModsInput = '';
        $this->modsModified = true;
        $this->syncListsToIni();
    }

    public function normalizeB42Prefixes(): void
    {
        $this->modIds = array_values(array_unique(array_map(function (string $id): string {
            $trimmed = trim($id);
            return ($trimmed !== '' && !str_starts_with($trimmed, '\\')) ? '\\' . $trimmed : $trimmed;
        }, $this->modIds)));
        $this->modsModified = true;
        $this->syncListsToIni();

        Notification::make()
            ->title('Added \\ prefix to all Mod IDs')
            ->success()
            ->send();
    }

    public function removeMod(int $index): void
    {
        unset($this->modIds[$index]);
        $this->modIds = array_values($this->modIds);
        $this->modsModified = true;
        $this->syncListsToIni();
    }

    public function moveModUp(int $index): void
    {
        if ($index > 0 && isset($this->modIds[$index])) {
            [$this->modIds[$index - 1], $this->modIds[$index]] = [$this->modIds[$index], $this->modIds[$index - 1]];
            $this->modsModified = true;
            $this->syncListsToIni();
        }
    }

    public function moveModDown(int $index): void
    {
        if (isset($this->modIds[$index + 1])) {
            [$this->modIds[$index + 1], $this->modIds[$index]] = [$this->modIds[$index], $this->modIds[$index + 1]];
            $this->modsModified = true;
            $this->syncListsToIni();
        }
    }

    public function addBulkWorkshop(): void
    {
        $tokens = preg_split('/[;\r\n,\s]+/', $this->bulkWorkshopInput) ?: [];
        foreach ($tokens as $token) {
            if (preg_match('/(?:id=|^)(\d{6,15})/', trim($token), $m)) {
                $id = $m[1];
                if (!in_array($id, $this->workshopIds, true)) {
                    $this->workshopIds[] = $id;
                }
            }
        }
        $this->bulkWorkshopInput = '';
        $this->modsModified = true;
        $this->syncListsToIni();
    }

    public function removeWorkshop(int $index): void
    {
        unset($this->workshopIds[$index]);
        $this->workshopIds = array_values($this->workshopIds);
        $this->modsModified = true;
        $this->syncListsToIni();
    }

    public function addMapEntry(): void
    {
        $map = trim($this->newMapInput);
        if ($map !== '' && !in_array($map, $this->mapList, true)) {
            $muldraughIdx = array_search('Muldraugh, KY', $this->mapList, true);
            if ($muldraughIdx !== false) {
                array_splice($this->mapList, $muldraughIdx, 0, [$map]);
            } else {
                $this->mapList[] = $map;
            }
        }
        $this->newMapInput = '';
        $this->modsModified = true;
        $this->syncListsToIni();
    }

    public function removeMapEntry(int $index): void
    {
        unset($this->mapList[$index]);
        $this->mapList = array_values($this->mapList);
        $this->modsModified = true;
        $this->syncListsToIni();
    }

    // --- Spawn Regions & Spawnpoints Actions ---

    public function addSpawnRegion(string $name = '', string $path = '', string $type = 'file'): void
    {
        $this->spawnRegions[] = [
            'name' => $name,
            'type' => $type,
            'path' => $path,
        ];
    }

    public function toggleSpawnRegionTown(string $town): void
    {
        foreach ($this->spawnRegions as $idx => $existing) {
            if (($existing['name'] ?? '') === $town) {
                unset($this->spawnRegions[$idx]);
                $this->spawnRegions = array_values($this->spawnRegions);
                $this->persistSharedCustomSpawns();
                return;
            }
        }

        $this->spawnRegions[] = [
            'name' => $town,
            'type' => 'file',
            'path' => "media/maps/{$town}/spawnpoints.lua",
            'enabled' => true,
        ];
        $this->persistSharedCustomSpawns();
    }

    public function addB42PresetTown(string $town): void
    {
        foreach ($this->spawnRegions as $existing) {
            if (($existing['name'] ?? '') === $town) {
                return;
            }
        }
        $this->spawnRegions[] = [
            'name' => $town,
            'type' => 'file',
            'path' => "media/maps/{$town}/spawnpoints.lua",
        ];
    }

    public function toggleCustomSpawnRegion(int $index): void
    {
        if (!isset($this->spawnRegions[$index])) {
            return;
        }
        $this->spawnRegions[$index]['enabled'] = !(($this->spawnRegions[$index]['enabled'] ?? true) !== false);
        $this->persistSharedCustomSpawns();
    }

    public function removeSpawnRegion(int $index): void
    {
        unset($this->spawnRegions[$index]);
        $this->spawnRegions = array_values($this->spawnRegions);
        $this->persistSharedCustomSpawns();
    }

    public function toggleCustomSpawnPoint(string $serverFile, int $index): void
    {
        $safeFile = app(ZomboidConfigService::class)->sanitizeServerLuaFilename($serverFile);
        $fileKey = isset($this->serverSpawnFiles[$serverFile][$index]) ? $serverFile : $safeFile;
        $targetPin = $this->serverSpawnFiles[$fileKey][$index] ?? null;
        if (!is_array($targetPin)) {
            return;
        }
        $nextEnabled = !(($targetPin['enabled'] ?? true) !== false);
        $sig = $this->pinCoordSignature($targetPin);

        foreach ($this->serverSpawnFiles as $f => $pins) {
            if (!is_array($pins)) {
                continue;
            }
            foreach ($pins as $idx => $pt) {
                if (is_array($pt) && $this->pinCoordSignature($pt) === $sig) {
                    $this->serverSpawnFiles[$f][$idx]['enabled'] = $nextEnabled;
                }
            }
        }
        $this->syncPrimarySpawnPoints();
        $this->persistSharedCustomSpawns();
    }

    public function removeSpawnPointFromFile(string $serverFile, int $index): void
    {
        $safeFile = app(ZomboidConfigService::class)->sanitizeServerLuaFilename($serverFile);
        $fileKey = isset($this->serverSpawnFiles[$serverFile][$index]) ? $serverFile : $safeFile;
        $targetPin = $this->serverSpawnFiles[$fileKey][$index] ?? null;
        if (!is_array($targetPin)) {
            return;
        }
        $sig = $this->pinCoordSignature($targetPin);

        foreach ($this->serverSpawnFiles as $f => $pins) {
            if (!is_array($pins)) {
                continue;
            }
            $this->serverSpawnFiles[$f] = array_values(array_filter(
                $pins,
                fn($pt): bool => !is_array($pt) || $this->pinCoordSignature($pt) !== $sig
            ));
        }
        $this->syncPrimarySpawnPoints();
        $this->persistSharedCustomSpawns();
    }

    private function pinCoordSignature(array $pt): string
    {
        $tx = ((int) ($pt['worldX'] ?? 0)) * 300 + ((int) ($pt['posX'] ?? 0));
        $ty = ((int) ($pt['worldY'] ?? 0)) * 300 + ((int) ($pt['posY'] ?? 0));
        $tz = (int) ($pt['posZ'] ?? 0);
        return ((string) ($pt['profession'] ?? 'unemployed')) . "|{$tx}|{$ty}|{$tz}";
    }

    private function persistSharedCustomSpawns(?ZomboidConfigService $service = null): void
    {
        if ($this->selectedSave === '' || $this->nodeUnreachable) {
            return;
        }
        try {
            $service ??= app(ZomboidConfigService::class);
            $service->saveSharedCustomSpawns(
                $this->getServer(),
                $this->selectedSave,
                $this->spawnRegions,
                $this->serverSpawnFiles,
                $this->serverConfigDir
            );
        } catch (Throwable) {
        }
    }

    public function removeSpawnPoint(int $index): void
    {
        $this->removeSpawnPointFromFile($this->primarySpawnPointsFile(), $index);
    }

    // --- Save Creation / Cloning ---

    public function openCreateModal(bool $clone = false, string $preset = 'default'): void
    {
        $this->cloneFromSave = $clone ? $this->selectedSave : '';
        $this->newSavePreset = $clone ? 'current' : $preset;
        if ($clone) {
            $this->newSaveName = $this->selectedSave !== '' ? "{$this->selectedSave}_copy" : '';
        } elseif ($preset === 'goobers') {
            $this->newSaveName = !in_array('Goobers', $this->availableSaves, true) ? 'Goobers' : 'Goobers_Custom';
        } elseif ($preset === 'current') {
            $this->newSaveName = '';
        } else {
            $this->newSaveName = !in_array($this->eggServerName, $this->availableSaves, true) ? $this->eggServerName : '';
        }
        $this->showCreateModal = true;
    }

    public function closeCreateModal(): void
    {
        $this->showCreateModal = false;
    }

    public function createSaveAction(ZomboidConfigService $service): void
    {
        $name = trim($this->newSaveName);
        if ($name === '') {
            Notification::make()->title('Enter a world save name.')->danger()->send();
            return;
        }

        try {
            $server = $this->getServer();
            if ($this->newSavePreset === 'current' && $this->selectedSave !== '') {
                $this->syncListsToIni();
                $this->syncPrimarySpawnPoints();
                $safeTarget = $service->sanitizeSaveName($name);
                $service->saveAllConfigs(
                    $server,
                    $safeTarget,
                    $this->iniData,
                    $this->sandboxData,
                    $this->spawnRegions,
                    $this->customSandboxTypes,
                    $this->serverConfigDir,
                    true,
                    $this->spawnPoints,
                    $this->serverSpawnFiles
                );
                $created = $safeTarget;
            } else {
                $created = $service->createSave(
                    $server,
                    $name,
                    $this->cloneFromSave !== '' ? $this->cloneFromSave : null,
                    $this->serverConfigDir,
                    $this->newSavePreset
                );
            }

            $this->availableSaves = $service->listSaves($server, $this->serverConfigDir);
            $this->selectedSave = $created;
            $this->loadSelectedSave($service);
            $this->showCreateModal = false;

            Notification::make()
                ->title("Created world save: {$created}")
                ->success()
                ->send();
        } catch (Throwable $e) {
            Notification::make()
                ->title('Failed to create save')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    // --- Save & Restart ---

    public function saveConfigs(ZomboidConfigService $service, ZomboidLuaSerializer $serializer): void
    {
        $this->persistConfigs($service, $serializer, false);
    }

    public function saveAndRestart(ZomboidConfigService $service, ZomboidLuaSerializer $serializer): void
    {
        $this->persistConfigs($service, $serializer, true);
    }

    private function persistConfigs(ZomboidConfigService $service, ZomboidLuaSerializer $serializer, bool $restart): void
    {
        if ($this->selectedSave === '') {
            Notification::make()->title('No world save selected.')->danger()->send();
            return;
        }

        try {
            if ($this->rawIniMode) {
                $this->iniData = $service->parseIni($this->rawIniContent);
                $this->syncListsFromIni();
            } else {
                $this->syncListsToIni();
            }

            if ($this->rawSandboxMode) {
                $parsed = $serializer->parseSandboxVars($this->rawSandboxContent);
                if (!empty($parsed)) {
                    $this->sandboxData = $service->normalizeSandboxTypes($parsed);
                    $this->captureCustomSandboxTypes();
                }
            } else {
                $this->sandboxData = $service->normalizeSandboxTypes($this->sandboxData, $this->customSandboxTypes);
            }

            if ($this->rawSpawnMode) {
                $this->spawnRegions = $serializer->parseSpawnRegions($this->rawSpawnContent);
                foreach ($this->spawnRegions as $reg) {
                    if (($reg['type'] ?? '') === 'serverfile' && trim((string) ($reg['path'] ?? '')) !== '') {
                        $safeFile = $service->sanitizeServerLuaFilename((string) $reg['path']);
                        if (!array_key_exists($safeFile, $this->serverSpawnFiles)) {
                            $this->serverSpawnFiles[$safeFile] = [];
                        }
                    }
                }
            }

            $rawTarget = $this->rawSpawnPointsFile !== '' ? $this->rawSpawnPointsFile : $this->primarySpawnPointsFile();
            if ($this->rawSpawnPointsMode) {
                $this->serverSpawnFiles[$rawTarget] = $serializer->parseSpawnPoints($this->rawSpawnPointsContent);
            }
            $this->syncPrimarySpawnPoints();

            $server = $this->getServer();
            $service->saveAllConfigs(
                $server,
                $this->selectedSave,
                $this->iniData,
                $this->sandboxData,
                $this->spawnRegions,
                $this->customSandboxTypes,
                $this->serverConfigDir,
                $this->modsModified,
                $this->spawnPoints,
                $this->serverSpawnFiles
            );

            $this->modsModified = false;
            $this->rawIniContent = $service->serializeIni($this->iniData, $this->rawIniContent);
            $this->rawSandboxContent = $serializer->serializeSandboxVars($this->sandboxData);
            $this->rawSpawnContent = $serializer->serializeSpawnRegions($this->spawnRegions);
            $this->rawSpawnPointsContent = $serializer->serializeSpawnPoints($this->serverSpawnFiles[$rawTarget] ?? []);

            if ($restart) {
                app(DaemonPowerRepository::class)->setServer($server)->send('restart');
                Notification::make()
                    ->title("Saved {$this->selectedSave} & restarted server")
                    ->success()
                    ->send();
            } else {
                Notification::make()
                    ->title("Saved {$this->selectedSave} to {$this->serverConfigDir}")
                    ->success()
                    ->send();
            }
        } catch (Throwable $e) {
            Notification::make()
                ->title('Error saving configs')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function getSandboxSchemaProperty(): array
    {
        return app(ZomboidConfigService::class)->getSandboxSchema();
    }

    public function getCustomSandboxKeysProperty(): array
    {
        $schema = $this->getSandboxSchemaProperty();
        $knownKeys = ['VERSION' => true];

        foreach ($schema as $group) {
            foreach ($group['fields'] as $field) {
                $knownKeys[$field['key']] = true;
            }
        }

        $custom = [];
        $flatten = function (array $arr, string $prefix = '') use (&$flatten, &$custom, $knownKeys): void {
            foreach ($arr as $k => $v) {
                $fullKey = $prefix === '' ? (string) $k : "{$prefix}.{$k}";
                if (is_array($v)) {
                    $flatten($v, $fullKey);
                } elseif (!isset($knownKeys[$fullKey])) {
                    $custom[$fullKey] = $v;
                }
            }
        };

        $flatten($this->sandboxData);
        return $custom;
    }

    /**
     * Auto-detect modded SandboxVars sections (nested mod tables + non-vanilla scalar keys) for per-mod Easy Mode tabs.
     *
     * @return array<string, array{key: string, label: string, fields: array<int, array{fullKey: string, label: string, type: string, value: mixed}>}>
     */
    public function getDetectedSandboxModsProperty(): array
    {
        $service = app(ZomboidConfigService::class);
        $vanillaTopKeys = array_flip(array_keys($service->defaultB42SandboxVars()));
        $vanillaTables = ['Basement', 'Map', 'ZombieLore', 'ZombieConfig', 'MultiplierConfig'];

        foreach ($this->getSandboxSchemaProperty() as $group) {
            foreach ($group['fields'] as $field) {
                $top = explode('.', (string) $field['key'])[0];
                $vanillaTopKeys[$top] = true;
            }
        }

        $humanize = static function (string $raw): string {
            $spaced = str_replace(['_', '.'], [' ', ' · '], $raw);
            return trim((string) preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $spaced));
        };

        $mods = [];
        $otherFields = [];

        foreach ($this->sandboxData as $topKey => $topVal) {
            $topName = (string) $topKey;
            if ($topName === 'VERSION') {
                continue;
            }

            if (is_array($topVal)) {
                if (in_array($topName, $vanillaTables, true)) {
                    continue;
                }
                $fields = [];
                $flattenMod = function (array $arr, string $prefix, string $shortPrefix = '') use (&$flattenMod, &$fields, $humanize): void {
                    foreach ($arr as $k => $v) {
                        $fullKey = "{$prefix}.{$k}";
                        $shortKey = $shortPrefix === '' ? (string) $k : "{$shortPrefix}.{$k}";
                        if (is_array($v)) {
                            $flattenMod($v, $fullKey, $shortKey);
                        } else {
                            $type = $this->customSandboxTypes[$fullKey] ?? match (true) {
                                is_bool($v) => 'bool',
                                is_int($v) => 'int',
                                is_float($v) => 'float',
                                default => 'string',
                            };
                            $fields[] = [
                                'fullKey' => $fullKey,
                                'label' => $humanize($shortKey),
                                'type' => $type,
                                'value' => $v,
                            ];
                        }
                    }
                };
                $flattenMod($topVal, $topName);
                if (!empty($fields)) {
                    $mods[$topName] = [
                        'key' => $topName,
                        'label' => $humanize($topName),
                        'fields' => $fields,
                    ];
                }
            } elseif (!isset($vanillaTopKeys[$topName])) {
                $type = $this->customSandboxTypes[$topName] ?? match (true) {
                    is_bool($topVal) => 'bool',
                    is_int($topVal) => 'int',
                    is_float($topVal) => 'float',
                    default => 'string',
                };
                $otherFields[] = [
                    'fullKey' => $topName,
                    'label' => $humanize($topName),
                    'type' => $type,
                    'value' => $topVal,
                ];
            }
        }

        if (!empty($otherFields)) {
            $mods['__other_mods'] = [
                'key' => '__other_mods',
                'label' => 'Other Mod Keys',
                'fields' => $otherFields,
            ];
        }

        return $mods;
    }

    private function detectServerPowerState(Server $server): void
    {
        try {
            $details = app(DaemonServerRepository::class)->setServer($server)->getDetails();
            $state = is_array($details)
                ? ($details['state'] ?? $details['attributes']['current_state'] ?? 'unknown')
                : ($details->state ?? 'unknown');
            $this->serverPowerState = strtolower((string) $state);
        } catch (Throwable) {
            $this->serverPowerState = 'unknown';
        }
    }

    private function captureCustomSandboxTypes(): void
    {
        $types = [];
        foreach ($this->getCustomSandboxKeysProperty() as $path => $val) {
            $types[$path] = match (true) {
                is_bool($val) => 'bool',
                is_int($val) => 'int',
                is_float($val) => 'float',
                default => 'string',
            };
        }
        $this->customSandboxTypes = $types;
    }

    private function syncListsFromIni(): void
    {
        $modsRaw = trim((string) ($this->iniData['Mods'] ?? ''));
        $this->modIds = $modsRaw === ''
            ? []
            : array_values(array_filter(array_map('trim', explode(';', $modsRaw)), fn($v) => $v !== ''));

        $wsRaw = trim((string) ($this->iniData['WorkshopItems'] ?? ''));
        $this->workshopIds = $wsRaw === ''
            ? []
            : array_values(array_filter(array_map('trim', explode(';', $wsRaw)), fn($v) => $v !== ''));

        $mapRaw = trim((string) ($this->iniData['Map'] ?? 'Muldraugh, KY'));
        $this->mapList = $mapRaw === ''
            ? ['Muldraugh, KY']
            : array_values(array_filter(array_map('trim', explode(';', $mapRaw)), fn($v) => $v !== ''));
    }

    private function syncListsToIni(): void
    {
        $this->iniData['Mods'] = implode(';', $this->modIds);
        $this->iniData['WorkshopItems'] = implode(';', $this->workshopIds);
        $this->iniData['Map'] = implode(';', $this->mapList);
    }

    private function clampCoord(int|string|null $value, int $max = 24000): int
    {
        return max(0, min($max, (int) $value));
    }

    private function primarySpawnPointsFile(): string
    {
        $base = $this->selectedSave !== '' ? $this->selectedSave : 'servertest';
        return app(ZomboidConfigService::class)->sanitizeServerLuaFilename("{$base}_spawnpoints.lua");
    }

    private function syncPrimarySpawnPoints(): void
    {
        $primary = $this->primarySpawnPointsFile();
        $this->spawnPoints = array_values($this->serverSpawnFiles[$primary] ?? []);
    }

    private function defaultTargetServerFile(): string
    {
        $service = app(ZomboidConfigService::class);
        $primary = $this->primarySpawnPointsFile();
        $firstServerFile = null;

        foreach ($this->spawnRegions as $reg) {
            if (($reg['type'] ?? '') === 'serverfile' && trim((string) ($reg['path'] ?? '')) !== '') {
                $safe = $service->sanitizeServerLuaFilename((string) $reg['path']);
                $firstServerFile ??= $safe;
                if ($safe === $primary) {
                    return $primary;
                }
            }
        }

        return $firstServerFile ?? $primary;
    }

    public function getManageModsUrlProperty(): string
    {
        try {
            if (\Illuminate\Support\Facades\Route::has('filament.server.pages.manage-mods')) {
                return route('filament.server.pages.manage-mods', ['tenant' => $this->getServer()]);
            }
            $current = static::getUrl();
            return preg_replace('#/zomboid-config(?:[/?#].*)?$#', '/manage-mods', $current) ?: '#';
        } catch (Throwable) {
            return 'manage-mods';
        }
    }

    private function getServer(): Server
    {
        /** @var Server $server */
        $server = Filament::getTenant();
        return $server;
    }
}
