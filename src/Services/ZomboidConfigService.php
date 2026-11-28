<?php

namespace ZomboidConfigManager\Services;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Throwable;

class ZomboidConfigService
{
    public const DEFAULT_SERVER_DIR = '.cache/Server';

    /** @var array<string, mixed>|null */
    private static ?array $sandboxSchemaCache = null;

    /** @var array<int, array<string, mixed>>|null */
    private static ?array $locationPresetsCache = null;

    /** @var array<int, string> */
    private const QUICK_VANILLA_TOWNS = [
        'Muldraugh, KY',
        'West Point, KY',
        'Rosewood, KY',
        'Riverside, KY',
        'Echo Creek, KY',
        'Irvington, KY',
        'Brandenburg, KY',
        'Ekron, KY',
    ];

    public function __construct(
        protected DaemonFileRepository $fileRepository,
        protected ZomboidLuaSerializer $luaSerializer
    ) {}

    public function resolveServerConfigDir(Server $server): string
    {
        $startup = '';
        try {
            $startup = (string) ($server->startup ?? '');
            if ($startup === '' && isset($server->egg)) {
                $startup = (string) ($server->egg->startup ?? '');
            }
        } catch (Throwable) {
            $startup = '';
        }

        if ($startup !== '' && preg_match('/-cachedir(?:=|\s+)["\']?([^"\'\s]+)["\']?/i', $startup, $matches)) {
            $rawCacheDir = $matches[1];
            $relativeCacheDir = $this->toContainerRelativePath($rawCacheDir);
            return $relativeCacheDir !== '' ? "{$relativeCacheDir}/Server" : 'Server';
        }

        $repo = $this->fileRepository->setServer($server);
        foreach (['.cache/Server', 'Zomboid/Server'] as $candidate) {
            try {
                $repo->getDirectory($candidate);
                return $candidate;
            } catch (Throwable) {
                // Try next candidate
            }
        }

        return self::DEFAULT_SERVER_DIR;
    }

    public function toContainerRelativePath(string $path): string
    {
        $normalized = str_replace('\\', '/', trim($path));
        $normalized = preg_replace('#^/home/container(?:/|$)#', '', $normalized) ?? $normalized;
        $normalized = preg_replace('#^\./+#', '', $normalized) ?? $normalized;
        return trim($normalized, '/');
    }

    public function resolveEggServerName(Server $server): string
    {
        try {
            $variables = $server->variables ?? [];
            foreach ($variables as $var) {
                $envName = is_array($var)
                    ? ($var['env_variable'] ?? '')
                    : ($var->env_variable ?? '');

                if ($envName === 'SERVER_NAME') {
                    $val = is_array($var)
                        ? ($var['server_value'] ?? $var['default_value'] ?? '')
                        : ($var->server_value ?? $var->default_value ?? '');

                    $trimmed = trim((string) $val);
                    if ($trimmed !== '') {
                        return $this->sanitizeSaveName($trimmed);
                    }
                }
            }
        } catch (Throwable) {
            // Fallback to default
        }

        return 'Pelican';
    }

    /**
     * Discover world saves by scanning <relativeServerDir>/*.ini and report node reachability.
     *
     * @return array{saves: array<int, string>, unreachable: bool, error: string}
     */
    public function discoverSaves(Server $server, ?string $serverDir = null): array
    {
        $repo = $this->fileRepository->setServer($server);
        $dir = $serverDir ?? $this->resolveServerConfigDir($server);

        try {
            $entries = $repo->getDirectory($dir);
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            $isNotFound = str_contains(strtolower($msg), 'not found')
                || str_contains(strtolower($msg), 'no such file')
                || str_contains(strtolower($msg), '404');

            return [
                'saves' => [],
                'unreachable' => !$isNotFound,
                'error' => $isNotFound ? '' : $msg,
            ];
        }

        $saves = [];
        foreach ($entries as $entry) {
            $name = is_array($entry) ? ($entry['name'] ?? '') : ($entry->name ?? '');
            $isFile = is_array($entry) ? ($entry['file'] ?? true) : ($entry->file ?? true);

            if ($isFile && str_ends_with($name, '.ini')) {
                $saves[] = substr($name, 0, -4);
            }
        }

        sort($saves, SORT_NATURAL | SORT_FLAG_CASE);

        return [
            'saves' => $saves,
            'unreachable' => false,
            'error' => '',
        ];
    }

    public function listSaves(Server $server, ?string $serverDir = null): array
    {
        return $this->discoverSaves($server, $serverDir)['saves'];
    }

    /**
     * Auto-detect modded maps installed in the container volume by scanning:
     * 1. steamapps/workshop/content/108600/<WorkshopID>/mods/<ModFolder>/media/maps/<MapFolder>
     * 2. .cache/mods/<ModFolder>/media/maps/<MapFolder>
     * 3. mods/<ModFolder>/media/maps/<MapFolder>
     *
     * @param array<int, string> $configuredWorkshopIds
     * @return array<int, array{folder: string, title: string, workshopId: string, modName: string, hasSpawnpoints: bool, spawnPath: string}>
     */
    public function detectModdedMaps(Server $server, array $configuredWorkshopIds = []): array
    {
        $repo = $this->fileRepository->setServer($server);
        $detected = [];

        // 1. Prioritize explicitly configured Workshop IDs, then installed folders, within a strict time budget
        $wsBase = 'steamapps/workshop/content/108600';
        $wsFolders = [];
        $startedAt = microtime(true);

        foreach ($configuredWorkshopIds as $id) {
            $cleanId = trim((string) $id);
            if ($cleanId !== '' && ctype_digit($cleanId)) {
                $wsFolders[$cleanId] = true;
            }
        }

        try {
            $installedEntries = $repo->getDirectory($wsBase);
            foreach ($installedEntries as $entry) {
                $name = is_array($entry) ? ($entry['name'] ?? '') : ($entry->name ?? '');
                $isFile = is_array($entry) ? ($entry['file'] ?? true) : ($entry->file ?? true);
                if (!$isFile && $name !== '' && ctype_digit((string) $name)) {
                    $wsFolders[(string) $name] = true;
                }
            }
        } catch (Throwable) {
            // Workshop folder not created yet
        }

        // Cap scan at 30 workshop items and 4.5s so Wings HTTP latency never stalls Livewire
        $wsIdsToScan = array_slice(array_keys($wsFolders), 0, 30);

        foreach ($wsIdsToScan as $wsId) {
            if ((microtime(true) - $startedAt) >= 4.5) {
                break;
            }
            $modsDir = "{$wsBase}/{$wsId}/mods";
            $this->scanModsFolderForMaps($repo, $modsDir, $wsId, $detected);
        }

        // 2. Also scan local .cache/mods and mods folders if time budget remains
        foreach (['.cache/mods', 'mods'] as $localModsDir) {
            if ((microtime(true) - $startedAt) >= 5.5) {
                break;
            }
            $this->scanModsFolderForMaps($repo, $localModsDir, 'local', $detected);
        }

        usort($detected, fn(array $a, array $b) => strcasecmp($a['title'], $b['title']));
        return array_values($detected);
    }

    private function scanModsFolderForMaps(
        DaemonFileRepository $repo,
        string $modsRoot,
        string $workshopId,
        array &$detected
    ): void {
        try {
            $modDirs = $repo->getDirectory($modsRoot);
        } catch (Throwable) {
            return;
        }

        foreach ($modDirs as $modEntry) {
            $modName = is_array($modEntry) ? ($modEntry['name'] ?? '') : ($modEntry->name ?? '');
            $isFile = is_array($modEntry) ? ($modEntry['file'] ?? true) : ($modEntry->file ?? true);
            if ($isFile || $modName === '' || str_starts_with($modName, '.')) {
                continue;
            }

            // Build 42 mods can have media/maps at <mod>/media/maps OR <mod>/42/media/maps or <mod>/common/media/maps
            $mapRoots = [
                "{$modsRoot}/{$modName}/media/maps",
                "{$modsRoot}/{$modName}/42/media/maps",
                "{$modsRoot}/{$modName}/common/media/maps",
            ];

            foreach ($mapRoots as $mapsDir) {
                try {
                    $mapEntries = $repo->getDirectory($mapsDir);
                } catch (Throwable) {
                    continue;
                }

                foreach ($mapEntries as $mapEntry) {
                    $mapFolder = is_array($mapEntry) ? ($mapEntry['name'] ?? '') : ($mapEntry->name ?? '');
                    $mapIsFile = is_array($mapEntry) ? ($mapEntry['file'] ?? true) : ($mapEntry->file ?? true);
                    if ($mapIsFile || $mapFolder === '' || str_starts_with($mapFolder, '.')) {
                        continue;
                    }

                    if (isset($detected[$mapFolder])) {
                        continue;
                    }

                    $title = $mapFolder;
                    $hasSpawnpoints = false;

                    try {
                        $insideMap = $repo->getDirectory("{$mapsDir}/{$mapFolder}");
                        foreach ($insideMap as $f) {
                            $fName = is_array($f) ? ($f['name'] ?? '') : ($f->name ?? '');
                            if ($fName === 'spawnpoints.lua') {
                                $hasSpawnpoints = true;
                            } elseif ($fName === 'map.info') {
                                $infoRaw = $this->readFileOrEmpty($repo, "{$mapsDir}/{$mapFolder}/map.info");
                                if ($infoRaw !== '' && preg_match('/^title\s*=\s*(.+)$/mi', $infoRaw, $m)) {
                                    $parsedTitle = trim($m[1]);
                                    if ($parsedTitle !== '') {
                                        $title = $parsedTitle;
                                    }
                                }
                            }
                        }
                    } catch (Throwable) {
                        // Ignore unreadable map subfolder
                    }

                    $detected[$mapFolder] = [
                        'folder' => $mapFolder,
                        'title' => $title,
                        'workshopId' => $workshopId,
                        'modName' => $modName,
                        'hasSpawnpoints' => $hasSpawnpoints,
                        'spawnPath' => "media/maps/{$mapFolder}/spawnpoints.lua",
                    ];
                }
            }
        }
    }

    public function loadSaveConfigs(Server $server, string $saveName, ?string $serverDir = null): array
    {
        $repo = $this->fileRepository->setServer($server);
        $dir = $serverDir ?? $this->resolveServerConfigDir($server);
        $safeName = $this->sanitizeSaveName($saveName);

        // Single directory listing avoids redundant Wings 404 round-trips on missing optional Lua files
        $existingFiles = null;
        try {
            $existingFiles = [];
            foreach ($repo->getDirectory($dir) as $entry) {
                $fName = is_array($entry) ? ($entry['name'] ?? '') : ($entry->name ?? '');
                if ($fName !== '') {
                    $existingFiles[strtolower((string) $fName)] = (string) $fName;
                }
            }
        } catch (Throwable) {
            $existingFiles = null;
        }

        $readIfPresent = function (string $filename) use ($repo, $dir, $existingFiles): string {
            if ($existingFiles !== null && !isset($existingFiles[strtolower($filename)])) {
                return '';
            }
            return $this->readFileOrEmpty($repo, "{$dir}/{$filename}");
        };

        $iniRaw = $readIfPresent("{$safeName}.ini");
        $sandboxRaw = $readIfPresent("{$safeName}_SandboxVars.lua");
        $spawnRaw = $readIfPresent("{$safeName}_spawnregions.lua");
        $spawnPointsRaw = $readIfPresent("{$safeName}_spawnpoints.lua");

        $iniData = $this->parseIni($iniRaw);
        $sandboxData = $sandboxRaw !== ''
            ? $this->luaSerializer->parseSandboxVars($sandboxRaw)
            : $this->defaultB42SandboxVars();

        $sandboxData = $this->normalizeSandboxTypes($sandboxData);

        $spawnRegions = $spawnRaw !== ''
            ? $this->luaSerializer->parseSpawnRegions($spawnRaw)
            : $this->defaultB42SpawnRegions();

        $spawnPoints = $spawnPointsRaw !== ''
            ? $this->luaSerializer->parseSpawnPoints($spawnPointsRaw)
            : [];

        $primarySpawnFile = "{$safeName}_spawnpoints.lua";
        $serverSpawnFiles = [$primarySpawnFile => $spawnPoints];

        $existingRegMap = [];
        $registerRegionIfMissing = function (array $reg) use (&$spawnRegions, &$existingRegMap): void {
            $name = trim((string) ($reg['name'] ?? ''));
            $type = ($reg['type'] ?? 'file') === 'serverfile' ? 'serverfile' : 'file';
            $path = $type === 'serverfile'
                ? $this->sanitizeServerLuaFilename((string) ($reg['path'] ?? ''))
                : trim((string) ($reg['path'] ?? ''));
            if ($path === '' && $name === '') {
                return;
            }
            if (isset($existingRegMap["{$type}|{$path}"]) || ($name !== '' && isset($existingRegMap["name|{$name}"]))) {
                return;
            }
            $spawnRegions[] = [
                'name' => $name !== '' ? $name : 'Custom Server Spawns',
                'type' => $type,
                'path' => $path,
                'enabled' => ($reg['enabled'] ?? true) !== false,
            ];
            $existingRegMap["{$type}|{$path}"] = true;
            if ($name !== '') {
                $existingRegMap["name|{$name}"] = true;
            }
        };

        foreach ($spawnRegions as $reg) {
            $t = ($reg['type'] ?? 'file') === 'serverfile' ? 'serverfile' : 'file';
            $p = $t === 'serverfile'
                ? $this->sanitizeServerLuaFilename((string) ($reg['path'] ?? ''))
                : trim((string) ($reg['path'] ?? ''));
            $n = trim((string) ($reg['name'] ?? ''));
            $existingRegMap["{$t}|{$p}"] = true;
            if ($n !== '') {
                $existingRegMap["name|{$n}"] = true;
            }
        }

        // Discover custom spawnregions & spawnpoints Lua files inside $dir (e.g. .cache/Server)
        $otherSaveSpawnPointFiles = [];
        if ($existingFiles !== null) {
            foreach ($existingFiles as $lowerName => $actualName) {
                if (str_ends_with($lowerName, '.ini')) {
                    $otherSave = $this->sanitizeSaveName(substr((string) $actualName, 0, -4));
                    if ($otherSave !== '' && $otherSave !== $safeName) {
                        $otherSaveSpawnPointFiles[strtolower("{$otherSave}_spawnpoints.lua")] = true;
                    }
                }
            }

            foreach ($existingFiles as $lowerName => $actualName) {
                if (!str_ends_with($lowerName, '.lua')) {
                    continue;
                }
                if (str_contains($lowerName, 'spawnregions') && $lowerName !== strtolower("{$safeName}_spawnregions.lua")) {
                    $otherRegRaw = $readIfPresent($actualName);
                    if ($otherRegRaw !== '') {
                        foreach ($this->luaSerializer->parseSpawnRegions($otherRegRaw) as $reg) {
                            $rName = trim((string) ($reg['name'] ?? ''));
                            $rType = ($reg['type'] ?? 'file') === 'serverfile' ? 'serverfile' : 'file';
                            $rPathLower = strtolower($this->sanitizeServerLuaFilename((string) ($reg['path'] ?? '')));
                            if ($rType === 'serverfile' && isset($otherSaveSpawnPointFiles[$rPathLower])) {
                                $reg['path'] = $primarySpawnFile;
                            }
                            if ($rType === 'serverfile' || !in_array($rName, self::QUICK_VANILLA_TOWNS, true)) {
                                $registerRegionIfMissing($reg);
                            }
                        }
                    }
                    continue;
                }
                if (str_contains($lowerName, 'spawnpoints')) {
                    $safeSpFile = $this->sanitizeServerLuaFilename($actualName);
                    $targetBucket = isset($otherSaveSpawnPointFiles[strtolower($safeSpFile)]) ? $primarySpawnFile : $safeSpFile;
                    $rawSp = $readIfPresent($actualName);
                    $parsedSp = $rawSp !== '' ? $this->luaSerializer->parseSpawnPoints($rawSp) : [];
                    if (!empty($parsedSp)) {
                        $existingPins = $serverSpawnFiles[$targetBucket] ?? [];
                        $existingSet = [];
                        foreach ($existingPins as $ep) {
                            $existingSet[implode('|', [(string) ($ep['profession'] ?? 'unemployed'), (int) ($ep['worldX'] ?? 0), (int) ($ep['worldY'] ?? 0), (int) ($ep['posX'] ?? 0), (int) ($ep['posY'] ?? 0), (int) ($ep['posZ'] ?? 0)])] = true;
                        }
                        foreach ($parsedSp as $np) {
                            $nk = implode('|', [(string) ($np['profession'] ?? 'unemployed'), (int) ($np['worldX'] ?? 0), (int) ($np['worldY'] ?? 0), (int) ($np['posX'] ?? 0), (int) ($np['posY'] ?? 0), (int) ($np['posZ'] ?? 0)]);
                            if (!isset($existingSet[$nk])) {
                                $existingSet[$nk] = true;
                                $existingPins[] = $np;
                            }
                        }
                        $serverSpawnFiles[$targetBucket] = $existingPins;
                    }
                }
            }
        }

        foreach ($spawnRegions as $region) {
            if (($region['type'] ?? '') !== 'serverfile') {
                continue;
            }
            $rawPath = trim((string) ($region['path'] ?? ''));
            if ($rawPath === '') {
                continue;
            }
            $safeFile = $this->sanitizeServerLuaFilename($rawPath);
            if (array_key_exists($safeFile, $serverSpawnFiles)) {
                continue;
            }
            $raw = $readIfPresent($safeFile);
            $serverSpawnFiles[$safeFile] = $raw !== ''
                ? $this->luaSerializer->parseSpawnPoints($raw)
                : [];
        }

        $this->mergeSharedCustomSpawns($server, $safeName, $spawnRegions, $serverSpawnFiles, $dir);

        // Ensure every non-empty serverfile / custom spawnpoints.lua in .cache/Server is referenced in SpawnRegions so PZ loads it in-game
        foreach ($serverSpawnFiles as $spFile => $pins) {
            if (!is_array($pins) || empty($pins)) {
                continue;
            }
            $safeSpFile = $this->sanitizeServerLuaFilename((string) $spFile);
            $hasRegionRef = false;
            foreach ($spawnRegions as $reg) {
                if (($reg['type'] ?? '') === 'serverfile'
                    && $this->sanitizeServerLuaFilename((string) ($reg['path'] ?? '')) === $safeSpFile) {
                    $hasRegionRef = true;
                    break;
                }
            }
            if (!$hasRegionRef) {
                $baseLabel = preg_replace('/_?spawnpoints\.lua$/i', '', $safeSpFile) ?? $safeSpFile;
                $baseLabel = trim(str_replace(['_', '-'], ' ', $baseLabel));
                $regionName = $safeSpFile === $primarySpawnFile || $baseLabel === ''
                    ? 'Custom Server Spawns'
                    : ('Custom: ' . ucwords($baseLabel));
                $registerRegionIfMissing([
                    'name' => $regionName,
                    'type' => 'serverfile',
                    'path' => $safeSpFile,
                    'enabled' => true,
                ]);
            }
        }

        $spawnPoints = array_values($serverSpawnFiles[$primarySpawnFile] ?? $spawnPoints);

        return [
            'iniRaw' => $iniRaw,
            'iniData' => $iniData,
            'sandboxRaw' => $sandboxRaw !== '' ? $sandboxRaw : $this->luaSerializer->serializeSandboxVars($sandboxData),
            'sandboxData' => $sandboxData,
            'spawnRaw' => $this->luaSerializer->serializeSpawnRegions($spawnRegions),
            'spawnRegions' => $spawnRegions,
            'spawnPointsRaw' => $this->luaSerializer->serializeSpawnPoints($spawnPoints),
            'spawnPoints' => $spawnPoints,
            'serverSpawnFiles' => $serverSpawnFiles,
        ];
    }

    /**
     * Fresh-merge and save all config files (.ini, _SandboxVars.lua, _spawnregions.lua, _spawnpoints.lua, and custom serverfiles)
     */
    public function saveAllConfigs(
        Server $server,
        string $saveName,
        array $iniData,
        array $sandboxData,
        array $spawnRegions,
        array $customTypes = [],
        ?string $serverDir = null,
        bool $modsDirty = true,
        ?array $spawnPoints = null,
        ?array $serverSpawnFiles = null
    ): void {
        $repo = $this->fileRepository->setServer($server);
        $dir = $serverDir ?? $this->resolveServerConfigDir($server);
        $safeName = $this->sanitizeSaveName($saveName);

        $this->ensureRelativeDirectory($repo, $dir);

        $existingIniRaw = $this->readFileOrEmpty($repo, "{$dir}/{$safeName}.ini");
        $latestIni = $existingIniRaw !== '' ? $this->parseIni($existingIniRaw) : [];

        $mergedIni = array_merge($latestIni, $iniData);
        if (!$modsDirty && !empty($latestIni)) {
            foreach (['Mods', 'WorkshopItems', 'Map'] as $modKey) {
                if (array_key_exists($modKey, $latestIni)) {
                    $mergedIni[$modKey] = $latestIni[$modKey];
                }
            }
        }

        $normalizedSandbox = $this->normalizeSandboxTypes($sandboxData, $customTypes);

        $iniContent = $this->serializeIni($mergedIni, $existingIniRaw);
        $sandboxContent = $this->luaSerializer->serializeSandboxVars($normalizedSandbox);
        $spawnContent = $this->luaSerializer->serializeSpawnRegions($spawnRegions);

        $repo->putContent("{$dir}/{$safeName}.ini", $iniContent);
        $repo->putContent("{$dir}/{$safeName}_SandboxVars.lua", $sandboxContent);
        $repo->putContent("{$dir}/{$safeName}_spawnregions.lua", $spawnContent);

        $primarySpawnFile = "{$safeName}_spawnpoints.lua";
        $wrotePrimary = false;

        if ($serverSpawnFiles !== null) {
            foreach ($serverSpawnFiles as $filename => $points) {
                if (!is_array($points)) {
                    continue;
                }
                $safeFile = $this->sanitizeServerLuaFilename((string) $filename);
                $repo->putContent("{$dir}/{$safeFile}", $this->luaSerializer->serializeSpawnPoints($points));
                if ($safeFile === $primarySpawnFile) {
                    $wrotePrimary = true;
                }
            }
        }

        if ($spawnPoints !== null && !$wrotePrimary) {
            $spawnPointsContent = $this->luaSerializer->serializeSpawnPoints($spawnPoints);
            $repo->putContent("{$dir}/{$primarySpawnFile}", $spawnPointsContent);
        }

        $filesForShared = $serverSpawnFiles ?? ($spawnPoints !== null ? [$primarySpawnFile => $spawnPoints] : []);
        $this->saveSharedCustomSpawns($server, $safeName, $spawnRegions, $filesForShared, $dir, false);
    }

    public function resolveSharedCustomSpawnsPath(?string $serverDir = null): string
    {
        $dir = trim((string) ($serverDir ?? self::DEFAULT_SERVER_DIR), '/');
        $parent = dirname($dir);
        return ($parent === '.' || $parent === '') ? 'pz_custom_spawns.json' : "{$parent}/pz_custom_spawns.json";
    }

    public function saveSharedCustomSpawns(
        Server $server,
        string $saveName,
        array $spawnRegions,
        array $serverSpawnFiles,
        ?string $serverDir = null,
        bool $writeActiveSave = true
    ): void {
        $repo = $this->fileRepository->setServer($server);
        $dir = $serverDir ?? $this->resolveServerConfigDir($server);
        $safeName = $this->sanitizeSaveName($saveName);
        $primaryFile = "{$safeName}_spawnpoints.lua";

        $this->ensureRelativeDirectory($repo, $dir);

        $normalizedFiles = [];
        foreach ($serverSpawnFiles as $rawKey => $pts) {
            if (!is_array($pts)) {
                continue;
            }
            $safeKey = $this->sanitizeServerLuaFilename((string) $rawKey);
            $normalizedFiles[$safeKey] = array_values(array_merge($normalizedFiles[$safeKey] ?? [], $pts));
        }

        if ($writeActiveSave) {
            $repo->putContent("{$dir}/{$safeName}_spawnregions.lua", $this->luaSerializer->serializeSpawnRegions($spawnRegions));
            $repo->putContent("{$dir}/{$primaryFile}", $this->luaSerializer->serializeSpawnPoints($normalizedFiles[$primaryFile] ?? []));
        }

        $customRegions = [];
        $referencedNonPrimary = [];
        foreach ($spawnRegions as $region) {
            $name = trim((string) ($region['name'] ?? ''));
            $type = ($region['type'] ?? 'file') === 'serverfile' ? 'serverfile' : 'file';
            $path = trim((string) ($region['path'] ?? ''));
            if ($type !== 'serverfile' && in_array($name, self::QUICK_VANILLA_TOWNS, true)) {
                continue;
            }
            if ($name === '' && $path === '') {
                continue;
            }

            $isPrimary = false;
            $pins = [];
            if ($type === 'serverfile' && $path !== '') {
                $safeFile = $this->sanitizeServerLuaFilename($path);
                $isPrimary = ($safeFile === $primaryFile);
                $path = $safeFile;
                $pins = array_values($normalizedFiles[$safeFile] ?? []);

                // Keep shared non-primary serverfile .lua written on disk so switching saves loads natively in PZ
                if (!$isPrimary) {
                    $referencedNonPrimary[$safeFile] = true;
                    $repo->putContent("{$dir}/{$safeFile}", $this->luaSerializer->serializeSpawnPoints($pins));
                }
            }

            $customRegions[] = [
                'name' => $name,
                'type' => $type,
                'path' => $path,
                'enabled' => ($region['enabled'] ?? true) !== false,
                'isPrimary' => $isPrimary,
                'pins' => $pins,
            ];
        }

        $extraFiles = [];
        foreach ($normalizedFiles as $file => $pins) {
            if ($file === $primaryFile || isset($referencedNonPrimary[$file]) || empty($pins)) {
                continue;
            }
            $extraFiles[$file] = $pins;
            $repo->putContent("{$dir}/{$file}", $this->luaSerializer->serializeSpawnPoints($pins));
        }

        // Keep other existing saves' _spawnregions.lua & primary _spawnpoints.lua synced in .cache/Server so PZ shows custom spawns regardless of which save boots
        $primaryPins = array_values($normalizedFiles[$primaryFile] ?? []);
        try {
            foreach ($repo->getDirectory($dir) as $entry) {
                $fName = is_array($entry) ? ($entry['name'] ?? '') : ($entry->name ?? '');
                if (!str_ends_with((string) $fName, '.ini')) {
                    continue;
                }
                $otherSave = $this->sanitizeSaveName(substr((string) $fName, 0, -4));
                if ($otherSave === '' || $otherSave === $safeName) {
                    continue;
                }
                $otherRegFile = "{$otherSave}_spawnregions.lua";
                $otherPrimarySp = "{$otherSave}_spawnpoints.lua";
                $otherRaw = $this->readFileOrEmpty($repo, "{$dir}/{$otherRegFile}");
                $otherRegs = $otherRaw !== '' ? $this->luaSerializer->parseSpawnRegions($otherRaw) : $this->defaultB42SpawnRegions();

                $vanillaOnly = array_values(array_filter(
                    $otherRegs,
                    fn(array $r): bool => ($r['type'] ?? 'file') !== 'serverfile' && in_array((string) ($r['name'] ?? ''), self::QUICK_VANILLA_TOWNS, true)
                ));
                $syncedCustom = [];
                foreach ($customRegions as $cr) {
                    $cPath = !empty($cr['isPrimary']) ? $otherPrimarySp : (string) ($cr['path'] ?? '');
                    if ($cPath === '') {
                        continue;
                    }
                    $syncedCustom[] = [
                        'name' => (string) ($cr['name'] ?? 'Custom Server Spawns'),
                        'type' => (string) ($cr['type'] ?? 'file'),
                        'path' => $cPath,
                        'enabled' => ($cr['enabled'] ?? true) !== false,
                    ];
                }
                $repo->putContent("{$dir}/{$otherRegFile}", $this->luaSerializer->serializeSpawnRegions(array_merge($vanillaOnly, $syncedCustom)));
                if (!empty($primaryPins)) {
                    $repo->putContent("{$dir}/{$otherPrimarySp}", $this->luaSerializer->serializeSpawnPoints($primaryPins));
                }
            }
        } catch (Throwable) {
            // Non-fatal if listing fails
        }

        $payload = [
            'primaryPins' => $primaryPins,
            'customRegions' => $customRegions,
            'extraFiles' => $extraFiles,
        ];

        $sharedPath = $this->resolveSharedCustomSpawnsPath($dir);
        $sharedParent = dirname($sharedPath);
        if ($sharedParent !== '.' && $sharedParent !== '') {
            $this->ensureRelativeDirectory($repo, $sharedParent);
        }
        $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (is_string($encoded)) {
            $repo->putContent($sharedPath, $encoded);
        }
    }

    public function mergeSharedCustomSpawns(
        Server $server,
        string $saveName,
        array &$spawnRegions,
        array &$serverSpawnFiles,
        ?string $serverDir = null
    ): void {
        $repo = $this->fileRepository->setServer($server);
        $dir = $serverDir ?? $this->resolveServerConfigDir($server);
        $safeName = $this->sanitizeSaveName($saveName);
        $primaryFile = "{$safeName}_spawnpoints.lua";

        $raw = $this->readFileOrEmpty($repo, $this->resolveSharedCustomSpawnsPath($dir));
        if ($raw === '') {
            return;
        }
        $shared = json_decode($raw, true);
        if (!is_array($shared)) {
            return;
        }

        $pinKey = static fn(array $p): string => implode('|', [
            (string) ($p['profession'] ?? 'unemployed'),
            (int) ($p['worldX'] ?? 0),
            (int) ($p['worldY'] ?? 0),
            (int) ($p['posX'] ?? 0),
            (int) ($p['posY'] ?? 0),
            (int) ($p['posZ'] ?? 0),
        ]);

        $mergePinsIntoFile = function (string $file, array $incomingPins) use (&$serverSpawnFiles, $pinKey): void {
            if (!isset($serverSpawnFiles[$file]) || !is_array($serverSpawnFiles[$file])) {
                $serverSpawnFiles[$file] = [];
            }
            $existingKeys = [];
            foreach ($serverSpawnFiles[$file] as $ep) {
                if (is_array($ep)) {
                    $existingKeys[$pinKey($ep)] = true;
                }
            }
            foreach ($incomingPins as $pin) {
                if (!is_array($pin)) {
                    continue;
                }
                if (!array_key_exists('enabled', $pin)) {
                    $pin['enabled'] = true;
                } else {
                    $pin['enabled'] = ($pin['enabled'] !== false);
                }
                $k = $pinKey($pin);
                if (!isset($existingKeys[$k])) {
                    $existingKeys[$k] = true;
                    $serverSpawnFiles[$file][] = $pin;
                }
            }
        };

        $existingRegionKeys = [];
        foreach ($spawnRegions as $reg) {
            $t = ($reg['type'] ?? 'file') === 'serverfile' ? 'serverfile' : 'file';
            $p = $t === 'serverfile'
                ? $this->sanitizeServerLuaFilename((string) ($reg['path'] ?? ''))
                : trim((string) ($reg['path'] ?? ''));
            $existingRegionKeys["{$t}|{$p}"] = true;
            $existingRegionKeys["name|" . trim((string) ($reg['name'] ?? ''))] = true;
        }

        foreach ($shared['customRegions'] ?? [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $name = trim((string) ($entry['name'] ?? ''));
            $type = ($entry['type'] ?? 'file') === 'serverfile' ? 'serverfile' : 'file';
            $targetPath = $type === 'serverfile'
                ? (!empty($entry['isPrimary']) ? $primaryFile : $this->sanitizeServerLuaFilename((string) ($entry['path'] ?? '')))
                : trim((string) ($entry['path'] ?? ''));

            if ($targetPath === '') {
                continue;
            }

            if (!isset($existingRegionKeys["{$type}|{$targetPath}"]) && !isset($existingRegionKeys["name|{$name}"])) {
                $spawnRegions[] = [
                    'name' => $name !== '' ? $name : 'Custom Server Spawns',
                    'type' => $type,
                    'path' => $targetPath,
                    'enabled' => ($entry['enabled'] ?? true) !== false,
                ];
                $existingRegionKeys["{$type}|{$targetPath}"] = true;
                $existingRegionKeys["name|{$name}"] = true;
            }

            if ($type === 'serverfile' && !empty($entry['pins']) && is_array($entry['pins'])) {
                $mergePinsIntoFile($targetPath, $entry['pins']);
            }
        }

        if (!empty($shared['primaryPins']) && is_array($shared['primaryPins'])) {
            $mergePinsIntoFile($primaryFile, $shared['primaryPins']);
        }

        foreach ($shared['extraFiles'] ?? [] as $extraFile => $extraPins) {
            if (!is_array($extraPins) || empty($extraPins)) {
                continue;
            }
            $safeExtra = $this->sanitizeServerLuaFilename((string) $extraFile);
            $mergePinsIntoFile($safeExtra, $extraPins);
        }

        if (!empty($serverSpawnFiles[$primaryFile]) && !isset($existingRegionKeys["serverfile|{$primaryFile}"])) {
            $spawnRegions[] = [
                'name' => 'Custom Server Spawns',
                'type' => 'serverfile',
                'path' => $primaryFile,
                'enabled' => true,
            ];
        }
    }

    /**
     * Create a new world save from "default" (Vanilla B42), "goobers" (Custom B42), or by cloning.
     */
    public function createSave(
        Server $server,
        string $newSaveName,
        ?string $cloneFrom = null,
        ?string $serverDir = null,
        string $preset = 'default'
    ): string {
        $repo = $this->fileRepository->setServer($server);
        $dir = $serverDir ?? $this->resolveServerConfigDir($server);
        $safeName = $this->sanitizeSaveName($newSaveName);

        $this->ensureRelativeDirectory($repo, $dir);

        if ($cloneFrom !== null && $cloneFrom !== '') {
            $cloneSafe = $this->sanitizeSaveName($cloneFrom);
            $loaded = $this->loadSaveConfigs($server, $cloneFrom, $dir);

            $oldPrimary = "{$cloneSafe}_spawnpoints.lua";
            $newPrimary = "{$safeName}_spawnpoints.lua";

            $spawnRegions = $loaded['spawnRegions'];
            foreach ($spawnRegions as $idx => $region) {
                if (($region['type'] ?? '') === 'serverfile') {
                    $safePath = $this->sanitizeServerLuaFilename((string) ($region['path'] ?? ''));
                    if ($safePath === $oldPrimary) {
                        $spawnRegions[$idx]['path'] = $newPrimary;
                    }
                }
            }

            $serverSpawnFiles = $loaded['serverSpawnFiles'] ?? null;
            if (is_array($serverSpawnFiles) && array_key_exists($oldPrimary, $serverSpawnFiles) && $oldPrimary !== $newPrimary) {
                $serverSpawnFiles[$newPrimary] = $serverSpawnFiles[$oldPrimary];
                unset($serverSpawnFiles[$oldPrimary]);
            }

            $this->saveAllConfigs(
                $server,
                $safeName,
                $loaded['iniData'],
                $loaded['sandboxData'],
                $spawnRegions,
                [],
                $dir,
                true,
                $loaded['spawnPoints'],
                $serverSpawnFiles
            );
            return $safeName;
        }

        if ($preset === 'goobers') {
            $goobers = $this->getGoobersPreset($safeName);
            $spawnRegions = $this->luaSerializer->parseSpawnRegions($goobers['spawnregionsRaw']);
            $primaryFile = "{$safeName}_spawnpoints.lua";
            $serverSpawnFiles = [$primaryFile => $this->luaSerializer->parseSpawnPoints($goobers['spawnpointsRaw'])];
            $this->mergeSharedCustomSpawns($server, $safeName, $spawnRegions, $serverSpawnFiles, $dir);

            $repo->putContent("{$dir}/{$safeName}.ini", $goobers['iniRaw']);
            $repo->putContent("{$dir}/{$safeName}_SandboxVars.lua", $goobers['sandboxRaw']);
            $repo->putContent("{$dir}/{$safeName}_spawnregions.lua", $this->luaSerializer->serializeSpawnRegions($spawnRegions));
            foreach ($serverSpawnFiles as $f => $pts) {
                $repo->putContent("{$dir}/" . $this->sanitizeServerLuaFilename((string) $f), $this->luaSerializer->serializeSpawnPoints($pts));
            }
            return $safeName;
        }

        // Vanilla Build 42 Default Preset
        $iniData = $this->defaultB42Ini($safeName);
        $sandboxData = $this->defaultB42SandboxVars();
        $spawnRegions = $this->defaultB42SpawnRegions();
        $primaryFile = "{$safeName}_spawnpoints.lua";
        $serverSpawnFiles = [$primaryFile => []];
        $this->mergeSharedCustomSpawns($server, $safeName, $spawnRegions, $serverSpawnFiles, $dir);

        $this->saveAllConfigs($server, $safeName, $iniData, $sandboxData, $spawnRegions, [], $dir, true, $serverSpawnFiles[$primaryFile] ?? [], $serverSpawnFiles);

        return $safeName;
    }

    public function getGoobersPreset(string $saveName = 'Goobers'): array
    {
        $iniRaw = '# Players can hurt and kill other players
PVP=true

# PVP is logged to admin chat
PVPLogToolChat=true

# PVP is logged to file
PVPLogToolFile=true

# Game time stops when there are no players online
PauseEmpty=true

# Toggles global chat on or off.
GlobalChat=true

ChatStreams=s,r,a,w,y,sh,f,all

# Clients may join without already having an account in the whitelist. If set to false, administrators must manually create username/password combos.
Open=true

# The first welcome message visible in the chat panel. This will be displayed immediately after player login. you can use RGB colours to chance the colour of the welcome message. You can also use < LINE>, without the space, to create a separate lines within your text. Use: \\<RGB:1,0,0> This message will show up red!
ServerWelcomeMessage=Welcome to the take over Rosewood Serber UwU! <LINE> <LINE> To interact with the Chat panel: press Tab, T, or Enter. <LINE> <LINE> The Tab key will change the target stream of the message. <LINE> <LINE> Global Streams: /all <LINE> Local Streams: /say, /yell <LINE> Special Steams: /whisper, /safehouse, /faction. <LINE> <LINE> Press the Up arrow to cycle through your message history. Click the Gear icon to customize chat. <LINE> <LINE> Yeah I wrote UwU on the startup sue me KEKW.

# Display usernames above player\'s heads in-game.
DisplayUserName=true

# Display first & last name above player\'s heads.
ShowFirstAndLastName=false

UsernameDisguises=false

HideDisguisedUserName=false

SwitchZombiesOwnershipEachUpdate=false

# Force every new player to spawn at these set x,y,z world coordinates. Find desired coordinates at map.projectzomboid.com. (Ignored when 0,0,0)
SpawnPoint=8455,11738,0

# Players can enter and leave PVP on an individual basis. A player can only hurt another player when at least one of them is in PVP mode - as shown by the unobscured skull and crossbones on the left of the screen. When SafetySystem=false, players are free to hurt each other at any time if PVP is enabled.
SafetySystem=true

# Display a skull icon over the head of players who have entered PVP mode
ShowSafety=true

# The time it takes for a player to enter and leave PVP mode Min: 0 Max: 1000 Default: 2
SafetyToggleTimer=2

# The delay before a player can enter or leave PVP mode again, having recently done so Min: 0 Max: 1000 Default: 3
SafetyCooldownTimer=3

# Min: 0 Max: 60 Default: 60
SafetyDisconnectDelay=60

# Item types new players spawn with. Separate multiple item types with commas. Example: Base.Axe,Base.Bag_BigHikingBag
SpawnItems=

# Default starting port for player data. If UDP, this is this one of two ports used. Min: 0 Max: 65535 Default: 16261
DefaultPort=16261

# Min: 0 Max: 65535 Default: 16262
UDPPort=16262

# Reset ID determines if the server has undergone a soft-reset. If this number does match the client, the client must create a new character. Used in conjunction with PlayerServerID. It is strongly advised that you backup these IDs somewhere Min: 0 Max: 2147483647 Default: 877102130
ResetID=9909183

# Enter the mod loading ID here. It can be found in \\Steam\\steamapps\\workshop\\modID\\mods\\modName\\info.txt
Mods=tsarslib;damnlib;MinimalDisplayBarsNutritionsB42;REDLIBRARY;RepairAnyClothes;SpnOpenClothBase;SpnCloth;VanillaGearExpanded;Waterpipes;AliceGear;Military_Tool_Kit;1967ChevyImpala;1970WHITEFREIGHTLINERCOE;69charger;78amgeneralM35A2extra;82oshkoshM911;83amgeneralM923;87fordB700;87toyotaCorolla;88toyotaHilux;90pierceArrow;92amgeneralM998;92amgeneralM998LFOR;autotsartrailers;B42FRUsedCarsAnimAlpha;BackcountryATV;DotolWaterTankTrucks;DotolWaterTankTrucks_KI5_Addon;NepWreckWorkingCars;rSemiTruck;UnclearOpaqueHoppableFade;KnoxAntidote;Sprockets

# Enter the foldername of the mod found in \\Steam\\steamapps\\workshop\\modID\\mods\\modName\\media\\maps\\
Map=Muldraugh, KY

# Kick clients whose game files don\'t match the server\'s.
DoLuaChecksum=true

DenyLoginOnOverloadedServer=true

# Shows the server on the in-game browser. (Note: Steam-enabled servers are always visible in the Steam server browser)
Public=false

# Name of the server displayed in the in-game browser and, if applicable, the Steam browser
PublicName=BearlyPubleec

# Description displayed in the in-game public server browser. Typing   will create a new line in your description
PublicDescription=

# Maximum number of players that can be on the server at one time. This excludes admins.
# WARNING: Server player counts above 32 will potentially result in poor map streaming and desync. Please advance with caution. Min: 1 Max: 254 Default: 32
MaxPlayers=32

# Ping limit, in milliseconds, before a player is kicked from the server. (Set to 0 to disable) Min: 0 Max: 2147483647 Default: 0
PingLimit=0

# Items will not respawn in buildings that players have claimed as a safehouse
SafehousePreventsLootRespawn=true

# Remove player accounts from the whitelist after death. This prevents players creating a new character after death on Open=false servers
DropOffWhiteListAfterDeath=false

# All forms of fire are disabled - except for campfires
NoFire=false

# If checked, every time a player dies a global message will be displayed in the chat
AnnounceDeath=true

# If checked, every time an animal dies a global message will be displayed in the chat
AnnounceAnimalDeath=false

# Loaded parts of the map are saved after this set number of real-world minutes have passed. (The map is usually saved only after clients leave a loaded area) Min: 0 Max: 2147483647 Default: 0
SaveWorldEveryMinutes=0

# Both admins and players can claim safehouses
PlayerSafehouse=false

# Only admins can claim safehouses
AdminSafehouse=false

# Allow non-members to enter a safehouse without being invited
SafehouseAllowTrepass=true

# Allow fire to damage safehouses
SafehouseAllowFire=true

# Allow non-members to take items from safehouses
SafehouseAllowLoot=true

# Players will respawn in a safehouse that they were a member of before they died
SafehouseAllowRespawn=false

# Players must have survived this number of in-game days before they are allowed to claim a safehouse Min: 0 Max: 2147483647 Default: 0
SafehouseDaySurvivedToClaim=0

# Players are automatically removed from a safehouse they have not visited for this many real-world hours Min: 0 Max: 2147483647 Default: 144
SafeHouseRemovalTime=144

# Governs whether players can claim non-residential buildings.
SafehouseAllowNonResidential=false

SafehouseDisableDisguises=true

# Min: 0 Max: 2147483647 Default: 20000
MaxSafezoneSize=20000

# Allow players to destroy world objects with sledgehammers
AllowDestructionBySledgehammer=true

# Allow players to destroy world objects only in their safehouse (require AllowDestructionBySledgehammer to true).
SledgehammerOnlyInSafehouse=false

War=false

# Time in seconds before the war starts. Min: 60 Max: 2147483647 Default: 600
WarStartDelay=600

# War duration in seconds. Min: 60 Max: 2147483647 Default: 3600
WarDuration=3600

# Safehouse hit points limit. Min: 0 Max: 2147483647 Default: 3
WarSafehouseHitPoints=3

# ServerPlayerID determines if a character is from another server, or single player. This value may be changed by soft resets. If this number does match the client, the client must create a new character. This is used in conjunction with ResetID. It is strongly advised that you backup these IDs somewhere
ServerPlayerID=1500832501

# The port for the RCON (Remote Console) Min: 0 Max: 65535 Default: 27015
RCONPort=27015

# RCON password (Pick a strong password)
RCONPassword=

# Enables global text chat integration with a Discord channel
DiscordEnable=false

# Discord bot access token
DiscordToken=

# The Discord chat channel name
DiscordChatChannel=

# The Discord logs channel name
DiscordLogChannel=

# The Discord commands channel name
DiscordCommandChannel=

# The Slack incoming webhook URL
WebhookAddress=

# Clients must know this password to join the server. (Ignored when hosting a server via the Host button)
Password=noodle

# Limits the number of different accounts a single Steam user may create on this server. Ignored when using the Hosts button. Min: 0 Max: 2147483647 Default: 0
MaxAccountsPerUser=0

# Allow co-op/splitscreen players
AllowCoop=true

# Players are allowed to sleep when their survivor becomes tired, but they do not NEED to sleep
SleepAllowed=false

# Players get tired and need to sleep. (Ignored if SleepAllowed=false)
SleepNeeded=false

# WIP: Activating this setting may cause visual desynchronization of player positions.
KnockedDownAllowed=false

SneakModeHideFromOtherPlayers=true

UltraSpeedDoesnotAffectToAnimals=false

# List Workshop Mod IDs for the server to download. Each must be separated by a semicolon. Example: WorkshopItems=514427485;513111049
WorkshopItems=3402491515;3171167894;3388844542;3705029261;2142622992;2812326159;2684285534;3401134276;3546314080;3610005735;2705406713;3677217949;3409946507;3631989559;2799152995;2618213077;2811383142;3110911330;3779315249;3435796523;2942793445;2642541073;3362376892;3402493701;3683878228;3797252119;3753313963;3428369137;3409472393;3799523320;3670133839;3800471544

# Show Steam usernames and avatars in the Players list.
SteamScoreboard=false

# Enable the Steam VAC system
SteamVAC=true

# Attempt to configure a UPnP-enabled internet gateway to automatically setup port forwarding rules. The server will fall back to default ports if this fails
UPnP=false

# VOIP is enabled when checked
VoiceEnable=true

# The minimum tile distance over which VOIP sounds can be heard. Min: 0.00 Max: 100000.00 Default: 10.00
VoiceMinDistance=10.0

# The maximum tile distance over which VOIP sounds can be heard. Min: 0.00 Max: 100000.00 Default: 100.00
VoiceMaxDistance=100.0

# Toggle directional audio for VOIP
Voice3D=true

# Min: 10.00 Max: 150.00 Default: 70.00
SpeedLimit=70.0

LoginQueueEnabled=false

# Min: 20 Max: 1200 Default: 60
LoginQueueConnectTimeout=60

# Set the IP from which the server is broadcast. This is for network configurations with multiple IP addresses, such as server farms
server_browser_announced_ip=

# Players can respawn in-game at the coordinates where they died
PlayerRespawnWithSelf=false

# Players can respawn in-game at a split screen / Remote Play player\'s location
PlayerRespawnWithOther=false

# Governs how fast time passes while players sleep. Value multiplies the speed of the time that passes during sleeping. Min: 1.00 Max: 100.00 Default: 40.00
FastForwardMultiplier=40.0

# Safehouse acts like a normal house if an owner of the safehouse is connected (so secure when the owner is offline)
DisableSafehouseWhenOwnerConnected=false

# Players can create factions when true
Faction=true

# Players must survive this number of in-game days before being allowed to create a faction Min: 0 Max: 2147483647 Default: 0
FactionDaySurvivedToCreate=0

# Number of players required as faction members before the faction owner can create a group tag Min: 1 Max: 2147483647 Default: 1
FactionPlayersRequiredForTag=1

# Disables radio transmissions from players with an access level
DisableRadioStaff=false

# Disables radio transmissions from players with \'admin\' access level
DisableRadioAdmin=true

# Disables radio transmissions from players with \'gm\' access level
DisableRadioGM=true

# Disables radio transmissions from players with \'overseer\' access level
DisableRadioOverseer=false

# Disables radio transmissions from players with \'moderator\' access level
DisableRadioModerator=false

# Disables radio transmissions from invisible players
DisableRadioInvisible=true

# Semicolon-separated list of commands that will not be written to the cmd.txt server log. For example:  -vehicle. Inputting * means do NOT write any vehicle command. Inputting:  +vehicle.installPart means DO write that command
ClientCommandFilter=-vehicle.*;+vehicle.damageWindow;+vehicle.fixPart;+vehicle.installPart;+vehicle.uninstallPart

# Semicolon-separated list of actions that will be written to the ClientActionLogs.txt server log.
ClientActionLogs=ISEnterVehicle;ISExitVehicle;ISTakeEngineParts;

# Track changes in player perk levels in PerkLog.txt server log
PerkLogs=true

# Maximum number of items that can be placed in a container.  Zero means there is no limit. (PLEASE NOTE: This includes individual small items such as nails. A limit of 50 will mean only 50 nails can be stored.) Min: 0 Max: 9000 Default: 0
ItemNumbersLimitPerContainer=0

# Number of days before old blood splats are removed.
# Removal happens when map chunks are loaded.
# Zero means they will never disappear Min: 0 Max: 365 Default: 0
BloodSplatLifespanDays=0

# Allow use of non-ASCII (cyrillic etc) characters in usernames
AllowNonAsciiUsername=false

BanKickGlobalSound=true

# If enabled, when HoursForCorpseRemoval triggers, it will also remove player\'s corpses from the ground.
RemovePlayerCorpsesOnCorpseRemoval=false

# If true, player can use the "delete all" button on bins.
TrashDeleteAll=true

# If true, player can hit again when struck by another player.
PVPMeleeWhileHitReaction=false

# If true, players will have to mouse over someone to see their display name.
MouseOverToSeeDisplayName=true

# If true, automatically hide the player you can\'t see (like zombies).
HidePlayersBehindYou=true

# Damage multiplier for PVP melee attacks. Min: 0.00 Max: 500.00 Default: 30.00
PVPMeleeDamageModifier=30.0

# Damage multiplier for PVP ranged attacks. Min: 0.00 Max: 500.00 Default: 50.00
PVPFirearmDamageModifier=50.0

# Modify the range of zombie attraction to cars. (Lower values can help with lag.) Min: 0.00 Max: 10.00 Default: 0.50
CarEngineAttractionModifier=0.5

# Governs whether players bump (and knock over) other players when running through them.
PlayerBumpPlayer=false

# Controls display of remote players on the in-game map. 1=Hidden 2=Friends 3=Friends and nearby players 4=Everyone Min: 1 Max: 4 Default: 1
MapRemotePlayerVisibility=4

# Min: 1 Max: 300 Default: 5
BackupsCount=5

BackupsOnStart=true

BackupsOnVersionChange=true

# Min: 0 Max: 1500 Default: 0
BackupsPeriod=0

# Disables vehicle towing
DisableVehicleTowing=false

# Disables trailer towing
DisableTrailerTowing=false

# Disables burnt vehicle towing
DisableBurntTowing=false

# Path to the file with the list of words to be prohibited. Each word must be on a separate line
BadWordListFile=

# Path to the file with the list of words that should be allowed, even if they contain bad word. Each word should be on a separate line.
GoodWordListFile=

# What to do with the sender of a bad word in the chat: 1 - ban, 2 - kick, 3 - record the violation in the database, 4 - mute
BadWordPolicy=3

# The symbol or piece of text that will replace the bad word
BadWordReplacement=[HIDDEN]

# Disables safety system anti-cheat protection.
AntiCheatSafety=2

# Disables character speed anti-cheat protection.
AntiCheatSpeed=2

# Disables character no-clipping anti-cheat protection.
AntiCheatNoClip=4

# Disables character hit anti-cheat protection.
AntiCheatHit=2

# Disables packet exception checks anti-cheat protection.
AntiCheatPacketException=4

# Disables player permissions anti-cheat protection.
AntiCheatPermission=2

# Disables player XP anti-cheat protection.
AntiCheatXP=2

# Disables safehouse anti-cheat protection.
AntiCheatSafeHouse=2

# Disables player anti-cheat protection.
AntiCheatPlayer=2

# Disables checksum anti-cheat protection.
AntiCheatChecksum=2

# Sets the multiplayer update period in seconds. Statistics is disabled if value is 0. Min: 0 Max: 10 Default: 1
MultiplayerStatisticsPeriod=1

# Disables scoreboard.
DisableScoreboard=false

# Hides admins in the player list.
HideAdminsInPlayerList=false

# Sets the limit for processing network packets from each client on the server. Min: 100 Max: 1000 Default: 300
MaxPacketsPerSecond=300

# Shows player character coordinates in the lower right corner.
ShowCoordinates=false

# The worldgen seed used to generate the world.
# If you want to change this, put a new value in and delete map_worldgen.bin in your save directory.
Seed=RqUIUkkekNRKokbK

UsePhysicsHitReaction=false

# Min: 64 Max: 1024 Default: 200
ChatMessageCharacterLimit=200

# Min: 1 Max: 30 Default: 3
ChatMessageSlowModeTime=3';
        $sandboxRaw = 'SandboxVars = {
    VERSION = 6,
    -- Changing this also sets the "Population Multiplier" in Advanced Zombie Options. Default = Normal
    -- 1 = Insane
    -- 2 = Very High
    -- 3 = High
    -- 4 = Normal
    -- 5 = Low
    -- 6 = None
    Zombies = 4,
    -- How zombies are distributed across the map. Default = Urban Focused
    -- 1 = Urban Focused
    -- 2 = Uniform
    Distribution = 1,
    -- Controls whether some randomization is applied to zombie distribution.
    ZombieVoronoiNoise = true,
    -- How frequently new zombies are added to the world. Default = None
    -- 1 = High
    -- 2 = Normal
    -- 3 = Low
    -- 4 = None
    ZombieRespawn = 4,
    -- Zombie allowed to migrate to empty cells.
    ZombieMigrate = true,
    -- Default = 1 Hour, 30 Minutes
    -- 1 = 15 Minutes
    -- 2 = 30 Minutes
    -- 3 = 1 Hour
    -- 4 = 1 Hour, 30 Minutes
    -- 5 = 2 Hours
    -- 6 = 3 Hours
    -- 7 = 4 Hours
    -- 8 = 5 Hours
    -- 9 = 6 Hours
    -- 10 = 7 Hours
    -- 11 = 8 Hours
    -- 12 = 9 Hours
    -- 13 = 10 Hours
    -- 14 = 11 Hours
    -- 15 = 12 Hours
    -- 16 = 13 Hours
    -- 17 = 14 Hours
    -- 18 = 15 Hours
    -- 19 = 16 Hours
    -- 20 = 17 Hours
    -- 21 = 18 Hours
    -- 22 = 19 Hours
    -- 23 = 20 Hours
    -- 24 = 21 Hours
    -- 25 = 22 Hours
    -- 26 = 23 Hours
    -- 27 = Real-time
    DayLength = 4,
    StartYear = 1,
    -- Month in which the game starts. Default = July
    -- 1 = January
    -- 2 = February
    -- 3 = March
    -- 4 = April
    -- 5 = May
    -- 6 = June
    -- 7 = July
    -- 8 = August
    -- 9 = September
    -- 10 = October
    -- 11 = November
    -- 12 = December
    StartMonth = 6,
    -- Day of the month in which the games starts.
    StartDay = 9,
    -- Hour of the day in which the game starts. Default = 9 AM
    -- 1 = 7 AM
    -- 2 = 9 AM
    -- 3 = 12 PM
    -- 4 = 2 PM
    -- 5 = 5 PM
    -- 6 = 9 PM
    -- 7 = 12 AM
    -- 8 = 2 AM
    -- 9 = 5 AM
    StartTime = 1,
    -- Whether the time of day changes naturally, or it\'s always day/night. Default = Normal
    -- 1 = Normal
    -- 2 = Endless Day
    -- 3 = Endless Night
    DayNightCycle = 1,
    -- Whether weather changes or remains at a single state. Default = Normal
    -- 1 = Normal
    -- 2 = No Weather
    -- 3 = Endless Rain
    -- 4 = Endless Storm
    -- 5 = Endless Snow
    -- 6 = Endless Blizzard
    ClimateCycle = 1,
    -- Whether fog occurs naturally, never occurs, or is always present. Default = Normal
    -- 1 = Normal
    -- 2 = No Fog
    -- 3 = Endless Fog
    FogCycle = 1,
    -- How long after the default start date (July 9, 1993) that plumbing fixtures (eg. sinks) stop being infinite sources of water. Default = 0 - 30 Days
    -- 1 = Instant
    -- 2 = 0 - 30 Days
    -- 3 = 0 - 2 Months
    -- 4 = 0 - 6 Months
    -- 5 = 0 - 1 Year
    -- 6 = 0 - 5 Years
    -- 7 = 2 - 6 Months
    -- 8 = 6 - 12 Months
    -- 9 = Disabled
    WaterShut = 2,
    -- How long after the default start date (July 9, 1993) that the world\'s electricity turns off for good. Default = 14 - 30 Days
    -- 1 = Instant
    -- 2 = 14 - 30 Days
    -- 3 = 14 Days - 2 Months
    -- 4 = 14 Days - 6 Months
    -- 5 = 14 Days - 1 Year
    -- 6 = 14 Days - 5 Years
    -- 7 = 2 - 6 Months
    -- 8 = 6 - 12 Months
    -- 9 = Disabled
    ElecShut = 2,
    -- How long alarm batteries can last for after the power shuts off. Default = 0 - 30 Days
    -- 1 = Instant
    -- 2 = 0 - 30 Days
    -- 3 = 0 - 2 Months
    -- 4 = 0 - 6 Months
    -- 5 = 0 - 1 Year
    -- 6 = 0 - 5 Years
    AlarmDecay = 2,
    -- How long after the default start date (July 9, 1993) that plumbing fixtures (eg. sinks) stop being infinite sources of water. Min: -1 Max: 2147483647 Default: 14
    WaterShutModifier = 14,
    -- How long after the default start date (July 9, 1993) that the world\'s electricity turns off for good. Min: -1 Max: 2147483647 Default: 14
    ElecShutModifier = 14,
    -- How long alarm batteries can last for after the power shuts off. Min: -1 Max: 2147483647 Default: 14
    AlarmDecayModifier = 14,
    -- Any food that can rot or spoil. Min: 0.00 Max: 4.00 Default: 0.80
    FoodLootNew = 0.6,
    -- All other items that can be read, including books, fliers, and newspapers. Min: 0.00 Max: 4.00 Default: 0.60
    LiteratureLootNew = 0.6,
    -- Books that provide skill XP multipliers. Min: 0.00 Max: 4.00 Default: 0.60
    SkillBookLoot = 0.8,
    -- Items that teach recipes. Min: 0.00 Max: 4.00 Default: 0.60
    RecipeResourceLoot = 0.8,
    -- Medicine, bandages and first aid tools. Min: 0.00 Max: 4.00 Default: 0.60
    MedicalLootNew = 0.8,
    -- Fishing Rods, Tents, camping gear etc. Min: 0.00 Max: 4.00 Default: 0.60
    SurvivalGearsLootNew = 0.6,
    -- Canned and dried food, beverages. Min: 0.00 Max: 4.00 Default: 0.60
    CannedFoodLootNew = 0.6,
    -- Weapons that are not tools in other categories. Min: 0.00 Max: 4.00 Default: 0.60
    WeaponLootNew = 0.6,
    -- Also includes weapon attachments. Min: 0.00 Max: 4.00 Default: 1.20
    RangedWeaponLootNew = 1.2,
    -- Loose ammo, boxes and magazines. Min: 0.00 Max: 4.00 Default: 0.60
    AmmoLootNew = 0.6,
    -- Vehicle parts and the tools needed to install them. Min: 0.00 Max: 4.00 Default: 0.60
    MechanicsLootNew = 0.8,
    -- Everything else. Also affects foraging for all items in Town/Road zones. Min: 0.00 Max: 4.00 Default: 0.80
    OtherLootNew = 0.8,
    -- All wearable items that are not containers. Min: 0.00 Max: 4.00 Default: 0.60
    ClothingLootNew = 0.6,
    -- Backpacks and other wearable/equippable containers, eg. cases. Min: 0.00 Max: 4.00 Default: 0.60
    ContainerLootNew = 0.6,
    -- Keys for buildings/cars, key rings, and locks. Min: 0.00 Max: 4.00 Default: 0.40
    KeyLootNew = 0.4,
    -- VHS tapes and CDs. Min: 0.00 Max: 4.00 Default: 0.60
    MediaLootNew = 0.6,
    -- Spiffo items, plushies, and other collectible keepsake items eg. Photos. Min: 0.00 Max: 4.00 Default: 0.60
    MementoLootNew = 0.6,
    -- Items that are used in cooking, including those (eg. knives) which can be weapons. Does not include food. Includes both usable and unusable items. Min: 0.00 Max: 4.00 Default: 0.60
    CookwareLootNew = 0.6,
    -- Items and weapons that are used as ingredients for crafting or building. This is a general category that does not include items belonging to other categories such as Cookware or Medical. Does not include Tools. Min: 0.00 Max: 4.00 Default: 0.60
    MaterialLootNew = 0.6,
    -- Items and weapons which are used in both animal and plant agriculture, such as Seeds, Trowels, or Shovels. Min: 0.00 Max: 4.00 Default: 0.60
    FarmingLootNew = 0.6,
    -- Items and weapons which are Tools but don\'t fit in other categories such as Mechanics or Farming. Min: 0.00 Max: 4.00 Default: 0.60
    ToolLootNew = 0.6,
    -- <BHC> [!] It is recommended that you DO NOT change this. [!] <RGB:1,1,1>   Can be used to adjust the number of rolls made on loot tables when spawning loot. Will not reduce the number of rolls below 1. Can negatively affect performance if set to high values. It is highly recommended that this not be changed. Min: 0.10 Max: 100.00 Default: 1.00
    RollsMultiplier = 1.0,
    -- A comma-separated list of item types that won\'t spawn as ordinary loot.
    LootItemRemovalList = "",
    -- If enabled, items on the Loot Item Removal List, or that have their rarity set to \'None\', will not spawn in randomised world stories.
    RemoveStoryLoot = false,
    -- If enabled, items on the Loot Item Removal List, or that have their rarity set to \'None\', will not spawn worn by, or attached to, zombies.
    RemoveZombieLoot = false,
    -- If greater than 0, the spawn of loot is increased relative to the number of nearby zombies,  with the effect multiplied by this number. Min: 0 Max: 20 Default: 0
    ZombiePopLootEffect = 5,
    -- Min: 0.00 Max: 0.20 Default: 0.05
    InsaneLootFactor = 0.05,
    -- Min: 0.05 Max: 0.60 Default: 0.20
    ExtremeLootFactor = 0.2,
    -- Min: 0.20 Max: 1.00 Default: 0.60
    RareLootFactor = 0.6,
    -- Min: 0.60 Max: 2.00 Default: 1.00
    NormalLootFactor = 1.0,
    -- Min: 1.00 Max: 3.00 Default: 2.00
    CommonLootFactor = 2.0,
    -- Min: 2.00 Max: 4.00 Default: 3.00
    AbundantLootFactor = 3.0,
    -- The global temperature. Default = Normal
    -- 1 = Very Cold
    -- 2 = Cold
    -- 3 = Normal
    -- 4 = Hot
    -- 5 = Very Hot
    Temperature = 3,
    -- How often it rains. Default = Normal
    -- 1 = Very Dry
    -- 2 = Dry
    -- 3 = Normal
    -- 4 = Rainy
    -- 5 = Very Rainy
    Rain = 3,
    -- Number of days until the erosion system (which adds vines, long grass, new trees etc. to the world) will reach 100% growth. Default = Slow (200 Days)
    -- 1 = Very Fast (20 Days)
    -- 2 = Fast (50 Days)
    -- 3 = Normal (100 Days)
    -- 4 = Slow (200 Days)
    -- 5 = Very Slow (500 Days)
    ErosionSpeed = 4,
    -- For a custom Erosion Speed. Zero means use the Erosion Speed option. Maximum is 36,500 days (approximately 100 years). Min: -1 Max: 36500 Default: 0
    ErosionDays = 0,
    -- The speed of plant growth. Default = Normal
    -- 1 = Very Fast
    -- 2 = Fast
    -- 3 = Normal
    -- 4 = Slow
    -- 5 = Very Slow
    Farming = 1,
    -- How long it takes for food to break down in a composter. Default = 2 Weeks
    -- 1 = 1 Week
    -- 2 = 2 Weeks
    -- 3 = 3 Weeks
    -- 4 = 4 Weeks
    -- 5 = 6 Weeks
    -- 6 = 8 Weeks
    -- 7 = 10 Weeks
    -- 8 = 12 Weeks
    CompostTime = 1,
    -- How fast the player\'s hunger, thirst, and fatigue will decrease. Default = Normal
    -- 1 = Very Fast
    -- 2 = Fast
    -- 3 = Normal
    -- 4 = Slow
    -- 5 = Very Slow
    StatsDecrease = 3,
    -- The abundance of items found in Foraging mode. Default = Normal
    -- 1 = Very Poor
    -- 2 = Poor
    -- 3 = Normal
    -- 4 = Abundant
    -- 5 = Very Abundant
    NatureAbundance = 3,
    -- How likely the player is to activate a house alarm when breaking into a new house. Default = Sometimes
    -- 1 = Never
    -- 2 = Extremely Rare
    -- 3 = Rare
    -- 4 = Sometimes
    -- 5 = Often
    -- 6 = Very Often
    Alarm = 4,
    -- How frequently the doors of homes and buildings will be locked when discovered. Default = Very Often
    -- 1 = Never
    -- 2 = Extremely Rare
    -- 3 = Rare
    -- 4 = Sometimes
    -- 5 = Often
    -- 6 = Very Often
    LockedHouses = 6,
    -- Spawn with Chips, a Water Bottle, a Small Backpack, a Baseball Bat, and a Hammer.
    StarterKit = true,
    -- Nutritional value of food affects the player\'s condition. Turning this off will stop the player gaining or losing weight.
    Nutrition = true,
    -- How fast that food will spoil, inside or outside of a fridge. Default = Normal
    -- 1 = Very Fast
    -- 2 = Fast
    -- 3 = Normal
    -- 4 = Slow
    -- 5 = Very Slow
    FoodRotSpeed = 3,
    -- How effective a fridge will be at keeping food fresh for longer. Default = Normal
    -- 1 = Very Low
    -- 2 = Low
    -- 3 = Normal
    -- 4 = High
    -- 5 = Very High
    -- 6 = No decay
    FridgeFactor = 5,
    -- When greater than 0, loot will not respawn in zones that have been visited within this number of in-game hours. Min: 0 Max: 2147483647 Default: 0
    SeenHoursPreventLootRespawn = 0,
    -- When greater than 0, after X hours, all containers in towns and trailer parks in the world will respawn loot. To spawn loot a container must have been looted at least once. Loot respawn is not impacted by visibility or subsequent looting. Min: 0 Max: 2147483647 Default: 0
    HoursForLootRespawn = 0,
    -- Containers with a number of items greater, or equal to, this setting will not respawn. Min: 0 Max: 2147483647 Default: 5
    MaxItemsForLootRespawn = 0,
    -- Items will not respawn in buildings that players have barricaded or built in.
    ConstructionPreventsLootRespawn = true,
    -- A comma-separated list of item types that will be removed after HoursForWorldItemRemoval hours.
    WorldItemRemovalList = "Base.Hat, Base.Glasses, Base.Maggots, Base.Slug, Base.Slug2, Base.Snail, Base.Worm, Base.Dung_Mouse, Base.Dung_Rat",
    -- Number of hours since an item was dropped on the ground before it is removed.  Items are removed the next time that part of the map is loaded.   Zero means items are not removed. Min: 0.00 Max: 2147483647.00 Default: 24.00
    HoursForWorldItemRemoval = 24.0,
    -- If true, any items *not* in WorldItemRemovalList will be removed.
    ItemRemovalListBlacklistToggle = false,
    -- How long after the end of the world to begin. This will affect starting world erosion and food spoilage. Does not affect the starting date. Default = 0
    -- 1 = 0
    -- 2 = 1
    -- 3 = 2
    -- 4 = 3
    -- 5 = 4
    -- 6 = 5
    -- 7 = 6
    -- 8 = 7
    -- 9 = 8
    -- 10 = 9
    -- 11 = 10
    -- 12 = 11
    -- 13 = 12
    TimeSinceApo = 1,
    -- How much water plants will lose per day, and their ability to avoid disease. Default = Normal
    -- 1 = Very High
    -- 2 = High
    -- 3 = Normal
    -- 4 = Low
    -- 5 = Very Low
    PlantResilience = 3,
    -- The yield of plants when harvested. Default = Normal
    -- 1 = Very Poor
    -- 2 = Poor
    -- 3 = Normal
    -- 4 = Abundant
    -- 5 = Very Abundant
    PlantAbundance = 3,
    -- Recovery from being tired after performing actions. Default = Normal
    -- 1 = Very Fast
    -- 2 = Fast
    -- 3 = Normal
    -- 4 = Slow
    -- 5 = Very Slow
    EndRegen = 3,
    -- How regularly a helicopter passes over the Event Zone. Default = Once
    -- 1 = Never
    -- 2 = Once
    -- 3 = Sometimes
    -- 4 = Often
    Helicopter = 1,
    -- How often zombie-attracting metagame events like distant gunshots will occur. Default = Sometimes
    -- 1 = Never
    -- 2 = Sometimes
    -- 3 = Often
    MetaEvent = 2,
    -- How often events during the player\'s sleep, like nightmares, occur. Default = Never
    -- 1 = Never
    -- 2 = Sometimes
    -- 3 = Often
    SleepingEvent = 1,
    -- How much fuel is consumed by generators per in-game hour. Min: 0.00 Max: 100.00 Default: 0.10
    GeneratorFuelConsumption = 0.1,
    -- The chance of electrical generators spawning on the map. Default = Rare
    -- 1 = None (not recommended)
    -- 2 = Insanely Rare
    -- 3 = Extremely Rare
    -- 4 = Rare
    -- 5 = Normal
    -- 6 = Common
    -- 7 = Abundant
    GeneratorSpawning = 4,
    -- How often a looted map will have notes on it, written by a deceased survivor. Default = Sometimes
    -- 1 = Never
    -- 2 = Extremely Rare
    -- 3 = Rare
    -- 4 = Sometimes
    -- 5 = Often
    -- 6 = Very Often
    AnnotatedMapChance = 4,
    -- Adds free points during character creation. Min: -100 Max: 100 Default: 0
    CharacterFreePoints = 15,
    -- Gives player-built constructions extra hit points so they are  more resistant to zombie damage. Default = Normal
    -- 1 = Very Low
    -- 2 = Low
    -- 3 = Normal
    -- 4 = High
    -- 5 = Very High
    ConstructionBonusPoints = 3,
    -- The level of ambient lighting at night. Default = Normal
    -- 1 = Pitch Black
    -- 2 = Dark
    -- 3 = Normal
    -- 4 = Bright
    NightDarkness = 3,
    -- The time from dusk to dawn. Default = Normal
    -- 1 = Always Night
    -- 2 = Long
    -- 3 = Normal
    -- 4 = Short
    -- 5 = Always Day
    NightLength = 3,
    -- If survivors can get broken limbs from impacts, zombie damage, falls etc.
    BoneFracture = true,
    -- The impact that injuries have on your body, and their healing time. Default = Normal
    -- 1 = Low
    -- 2 = Normal
    -- 3 = High
    InjurySeverity = 2,
    -- How long, in hours, before dead zombie bodies disappear from the world.  If 0, maggots will not spawn on corpses. Min: -1.00 Max: 2147483647.00 Default: 216.00
    HoursForCorpseRemoval = 72.0,
    -- The impact that nearby decaying bodies has on the player\'s health and emotions. Default = Normal
    -- 1 = None
    -- 2 = Low
    -- 3 = Normal
    -- 4 = High
    -- 5 = Insane
    DecayingCorpseHealthImpact = 3,
    -- Whether nearby "living" zombies have the same impact on the player\'s health and emotions.
    ZombieHealthImpact = false,
    -- How much blood is sprayed on floors and walls by injuries. Default = Normal
    -- 1 = None
    -- 2 = Low
    -- 3 = Normal
    -- 4 = High
    -- 5 = Ultra Gore
    BloodLevel = 3,
    -- How quickly clothing degrades, becomes dirty, and bloodied. Default = Normal
    -- 1 = Disabled
    -- 2 = Slow
    -- 3 = Normal
    -- 4 = Fast
    ClothingDegradation = 3,
    -- If fires spread when started.
    FireSpread = true,
    -- Number of in-game days before rotten food is removed from the map.  -1 means rotten food is never removed. Min: -1 Max: 2147483647 Default: -1
    DaysForRottenFoodRemoval = -1,
    -- If enabled, generators will work on exterior tiles.  This will allow, for example, the powering of gas pumps.
    AllowExteriorGenerator = true,
    -- Maximum intensity of fog. Default = Normal
    -- 1 = Normal
    -- 2 = Moderate
    -- 3 = Low
    -- 4 = None
    MaxFogIntensity = 3,
    -- Maximum intensity of rain. Default = Normal
    -- 1 = Normal
    -- 2 = Moderate
    -- 3 = Low
    MaxRainFxIntensity = 1,
    -- If snow will accumulate on the ground.  If disabled, snow will still show on vegetation and rooftops.
    EnableSnowOnGround = true,
    -- If melee attacking slows you down.
    AttackBlockMovements = true,
    -- The chance of finding randomized buildings on the map (eg. burnt out houses,  ones containing loot stashes or dead bodies). Default = Rare
    -- 1 = Never
    -- 2 = Extremely Rare
    -- 3 = Rare
    -- 4 = Sometimes
    -- 5 = Often
    -- 6 = Very Often
    -- 7 = Always Tries
    SurvivorHouseChance = 3,
    -- The chance of road stories (eg. police roadblocks) spawning. Default = Rare
    -- 1 = Never
    -- 2 = Extremely Rare
    -- 3 = Rare
    -- 4 = Sometimes
    -- 5 = Often
    -- 6 = Very Often
    -- 7 = Always Tries
    VehicleStoryChance = 3,
    -- The chance of stories specific to map zones (eg. a campsite in a forest) spawning. Default = Rare
    -- 1 = Never
    -- 2 = Extremely Rare
    -- 3 = Rare
    -- 4 = Sometimes
    -- 5 = Often
    -- 6 = Very Often
    -- 7 = Always Tries
    ZoneStoryChance = 3,
    -- Allows you to select from every piece of clothing in the game when customizing your character
    AllClothesUnlocked = false,
    -- If tainted water will show a warning marking it as such.
    EnableTaintedWaterText = true,
    -- If vehicles will spawn.
    EnableVehicles = true,
    -- How frequently vehicles can be discovered on the map. Default = Low
    -- 1 = None
    -- 2 = Very Low
    -- 3 = Low
    -- 4 = Normal
    -- 5 = High
    CarSpawnRate = 3,
    -- General engine loudness to zombies. Min: 0.00 Max: 100.00 Default: 1.00
    ZombieAttractionMultiplier = 1.0,
    -- Whether found vehicles are locked, need keys to start etc.
    VehicleEasyUse = false,
    -- How full the gas tank of discovered vehicles will be. Default = Low
    -- 1 = Very Low
    -- 2 = Low
    -- 3 = Normal
    -- 4 = High
    -- 5 = Very High
    -- 6 = Full
    InitialGas = 2,
    -- If enabled, gas pumps will never run out of fuel
    FuelStationGasInfinite = false,
    -- The minimum amount of gasoline that can spawn in gas pumps. Check the "Advanced" box below to use a custom amount. Min: 0.00 Max: 1.00 Default: 0.00
    FuelStationGasMin = 0.0,
    -- The maximum amount of gasoline that can spawn in gas pumps. Check the "Advanced" box below to use a custom amount. Min: 0.00 Max: 1.00 Default: 0.80
    FuelStationGasMax = 0.7,
    -- The chance, as a percentage, that individual gas pumps will initially have no fuel. Min: 0 Max: 100 Default: 20
    FuelStationGasEmptyChance = 20,
    -- How likely cars will be locked Default = Sometimes
    -- 1 = Never
    -- 2 = Extremely Rare
    -- 3 = Rare
    -- 4 = Sometimes
    -- 5 = Often
    -- 6 = Very Often
    LockedCar = 3,
    -- How gas-hungry vehicles are. Min: 0.00 Max: 100.00 Default: 1.00
    CarGasConsumption = 1.0,
    -- General condition discovered vehicles will be in. Default = Normal
    -- 1 = Very Low
    -- 2 = Low
    -- 3 = Normal
    -- 4 = High
    -- 5 = Very High
    CarGeneralCondition = 3,
    -- The amount of damage dealt to vehicles that crash. Default = Normal
    -- 1 = Very Low
    -- 2 = Low
    -- 3 = Normal
    -- 4 = High
    -- 5 = Very High
    CarDamageOnImpact = 3,
    -- Damage received by the player from being crashed into. Default = None
    -- 1 = None
    -- 2 = Low
    -- 3 = Normal
    -- 4 = High
    -- 5 = Very High
    DamageToPlayerFromHitByACar = 1,
    -- If traffic jams consisting of wrecked cars  will appear on main roads.
    TrafficJam = true,
    -- How frequently discovered vehicles have active alarms. Default = Rare
    -- 1 = Never
    -- 2 = Extremely Rare
    -- 3 = Rare
    -- 4 = Sometimes
    -- 5 = Often
    -- 6 = Very Often
    CarAlarm = 3,
    -- If the player can get injured from being in a car accident.
    PlayerDamageFromCrash = true,
    -- How many in-game hours before a wailing siren shuts off. Min: 0.00 Max: 168.00 Default: 0.00
    SirenShutoffHours = 0.0,
    -- The chance of finding a vehicle with gas in its tank. Default = Normal
    -- 1 = Low
    -- 2 = Normal
    -- 3 = High
    ChanceHasGas = 2,
    -- Whether a player can discover a car that has been cared for  after the Knox infection struck. Default = Low
    -- 1 = None
    -- 2 = Low
    -- 3 = Normal
    -- 4 = High
    RecentlySurvivorVehicles = 2,
    -- If certain melee weapons will be able to strike multiple zombies in one hit.
    MultiHitZombies = false,
    -- Chance of being bitten when a zombie attacks from behind. Default = High
    -- 1 = Low
    -- 2 = Medium
    -- 3 = High
    RearVulnerability = 3,
    -- If zombies will head towards the sound of vehicle sirens.
    SirenEffectsZombies = true,
    -- Speed at which animals stats (hunger, thirst etc.) reduce. Default = Normal
    -- 1 = Ultra Fast
    -- 2 = Very Fast
    -- 3 = Fast
    -- 4 = Normal
    -- 5 = Slow
    -- 6 = Very Slow
    AnimalStatsModifier = 4,
    -- Speed at which animals stats (hunger, thirst etc.) reduce while in meta. Default = Normal
    -- 1 = Ultra Fast
    -- 2 = Very Fast
    -- 3 = Fast
    -- 4 = Normal
    -- 5 = Slow
    -- 6 = Very Slow
    AnimalMetaStatsModifier = 4,
    -- How long animals will be pregnant for before giving birth. Default = Normal
    -- 1 = Ultra Fast
    -- 2 = Very Fast
    -- 3 = Fast
    -- 4 = Normal
    -- 5 = Slow
    -- 6 = Very Slow
    AnimalPregnancyTime = 2,
    -- Speed at which animals age. Default = Normal
    -- 1 = Ultra Fast
    -- 2 = Very Fast
    -- 3 = Fast
    -- 4 = Normal
    -- 5 = Slow
    -- 6 = Very Slow
    AnimalAgeModifier = 2,
    -- Default = Normal
    -- 1 = Ultra Fast
    -- 2 = Very Fast
    -- 3 = Fast
    -- 4 = Normal
    -- 5 = Slow
    -- 6 = Very Slow
    AnimalMilkIncModifier = 3,
    -- Default = Normal
    -- 1 = Ultra Fast
    -- 2 = Very Fast
    -- 3 = Fast
    -- 4 = Normal
    -- 5 = Slow
    -- 6 = Very Slow
    AnimalWoolIncModifier = 3,
    -- The chance of finding animals in farm. Default = Often
    -- 1 = Never
    -- 2 = Extremely Rare
    -- 3 = Rare
    -- 4 = Sometimes
    -- 5 = Often
    -- 6 = Very Often
    -- 7 = Always
    AnimalRanchChance = 7,
    -- The number of hours grass will regrow after being  eaten by an animal or cut by the player. Min: 1 Max: 9999 Default: 240
    AnimalGrassRegrowTime = 240,
    -- If a meta (ie. not actually visible in-game) fox may attack  your chickens if the hutch\'s door is left open at night.
    AnimalMetaPredator = false,
    -- If on, animals will only mate during their breeding season (if any).  Otherwise they can reproduce/lay eggs all year round.
    AnimalMatingSeason = true,
    -- How long before baby animals will hatch from eggs. Default = Normal
    -- 1 = Ultra Fast
    -- 2 = Very Fast
    -- 3 = Fast
    -- 4 = Normal
    -- 5 = Slow
    -- 6 = Very Slow
    AnimalEggHatch = 3,
    -- If true, animal calls will attract nearby zombies.
    AnimalSoundAttractZombies = true,
    -- The chance of animals leaving tracks. Default = Sometimes
    -- 1 = Never
    -- 2 = Extremely Rare
    -- 3 = Rare
    -- 4 = Sometimes
    -- 5 = Often
    -- 6 = Very Often
    AnimalTrackChance = 4,
    -- The chance of creating a path for animals to be hunted. Default = Sometimes
    -- 1 = Never
    -- 2 = Extremely Rare
    -- 3 = Rare
    -- 4 = Sometimes
    -- 5 = Often
    -- 6 = Very Often
    AnimalPathChance = 4,
    -- The frequency and intensity of eg. rats in infested buildings. Min: 0 Max: 50 Default: 25
    MaximumRatIndex = 25,
    -- How long it takes for the Maximum Vermin Index to be reached. Min: 0 Max: 365 Default: 90
    DaysUntilMaximumRatIndex = 90,
    -- If a piece of media hasn\'t been fully seen or read, this setting determines whether it\'s displayed fully, displayed as "???", or hidden completely. Default = Completely hidden
    -- 1 = Fully revealed
    -- 2 = Shown as ???
    -- 3 = Completely hidden
    MetaKnowledge = 3,
    -- If true, you will be able to see any recipes that can be done with a station, even if you haven\'t learnt them yet.
    SeeNotLearntRecipe = true,
    -- If a building has more than this amount of rooms it will not be looted. Min: 0 Max: 200 Default: 50
    MaximumLootedBuildingRooms = 50,
    -- If poison can be added to food. Default = True
    -- 1 = True
    -- 2 = False
    -- 3 = Only bleach poisoning is disabled
    EnablePoisoning = 1,
    -- If/when maggots can spawn in corpses. Default = In and Around Bodies
    -- 1 = In and Around Bodies
    -- 2 = In Bodies Only
    -- 3 = Never
    MaggotSpawn = 1,
    -- The higher the value, the longer lightbulbs last before breaking.  If 0, lightbulbs will never break.  Does not affect vehicle headlights. Min: 0.00 Max: 1000.00 Default: 2.00
    LightBulbLifespan = 2.0,
    -- The abundance of fish in rivers and lakes. Default = Poor
    -- 1 = Very Poor
    -- 2 = Poor
    -- 3 = Normal
    -- 4 = Abundant
    -- 5 = Very Abundant
    FishAbundance = 3,
    -- When a skill is at this level or above, television/VHS/other media  will not provide XP for it. Min: 0 Max: 10 Default: 3
    LevelForMediaXPCutoff = 8,
    -- When a skill is at this level or above, scrapping furniture does not provide XP for the relevant skill. Does not apply to Electrical. Min: 0 Max: 10 Default: 0
    LevelForDismantleXPCutoff = 0,
    -- Number of days before old blood splats are removed. Removal happens when map chunks are loaded. 0 means they will never disappear. Min: 0 Max: 365 Default: 0
    BloodSplatLifespanDays = 0,
    -- Number of days before one can benefit from reading previously read literature items. Min: 1 Max: 365 Default: 45
    LiteratureCooldown = 45,
    -- If there are diminishing returns on bonus trait points provided from selecting multiple negative traits. Default = None
    -- 1 = None
    -- 2 = 1 point penalty for every 3 negative traits selected
    -- 3 = 1 point penalty for every 2 negative traits selected
    -- 4 = 1 point penalty for every negative trait selected after the first
    NegativeTraitsPenalty = 1,
    -- The number of in-game minutes it takes to read one page of a skill book. Min: 0.00 Max: 60.00 Default: 2.00
    MinutesPerPage = 0.05,
    -- When enabled, crops and herbs grown inside buildings will die. Does not affect houseplants.
    KillInsideCrops = true,
    -- When enabled, the growth of plants is affected by seasons.
    PlantGrowingSeasons = true,
    -- <BHC> [!] It is recommended that you DO NOT change this. Changing this can result in performance issues. [!] <RGB:1,1,1>   When enabled, dirt can be placed, and farming performed on other than the ground level.
    PlaceDirtAboveground = false,
    -- The speed of plant growth. Min: 0.10 Max: 100.00 Default: 1.00
    FarmingSpeedNew = 3.0,
    -- The abundance of harvested crops. Min: 0.10 Max: 10.00 Default: 1.00
    FarmingAmountNew = 1.0,
    -- The chance that any building will already be looted when found. Check the "Advanced" box below to use a custom number. Min: 0 Max: 200 Default: 25
    MaximumLooted = 25,
    -- How long it takes for Maximum Looted Building Chance to be reached. Min: 0 Max: 3650 Default: 90
    DaysUntilMaximumLooted = 90,
    -- The chance that any rural building will already be looted when found. Check the "Advanced" box below to use a custom number. Min: 0.00 Max: 2.00 Default: 0.50
    RuralLooted = 0.5,
    -- The maximum loot that won\'t spawn when Days Until Maximum Diminished Loot is reached. Check the "Advanced" box below to use an exact percentage. Min: 0 Max: 100 Default: 20
    MaximumDiminishedLoot = 20,
    -- How long it takes for Maximum Diminished Loot Percentage to be reached. Min: 0 Max: 3650 Default: 3650
    DaysUntilMaximumDiminishedLoot = 3650,
    -- Functions as a multiplier when applying muscle strain from swinging weapons or carrying heavy loads. Min: 0.00 Max: 10.00 Default: 0.70
    MuscleStrainFactor = 0.7,
    -- Functions as a multiplier when applying discomfort from worn items. Min: 0.00 Max: 10.00 Default: 0.80
    DiscomfortFactor = 0.8,
    -- If greater than zero damage can be taken from serious wound infections. Min: 0.00 Max: 10.00 Default: 1.00
    WoundInfectionFactor = 1.0,
    -- If true clothing with randomized tints will not be so dark to be virtually black.
    NoBlackClothes = true,
    -- Disables the failure chances when climbing sheet ropes or over walls.
    EasyClimbing = false,
    -- The maximum hours of fuel that can be placed in a campfire, wood stove etc. Min: 1 Max: 168 Default: 8
    MaximumFireFuelHours = 8,
    -- Replaces Chance-To-Hit mechanics with Chance-To-Damage calculations.  This mode prioritizes player aiming. Default = Zombies only
    -- 1 = Disabled
    -- 2 = Zombies only
    -- 3 = All types of target
    FirearmUseDamageChance = 2,
    -- A multiplier for the distance at which zombies can hear gunshots. Min: 0.20 Max: 2.00 Default: 1.00
    FirearmNoiseMultiplier = 1.0,
    -- Multiplier for firearm jamming chance. 0 disables jamming. Min: 0.00 Max: 10.00 Default: 1.00
    FirearmJamMultiplier = 0.4,
    -- Multiplier for Moodle effects on hit chance. 0 disables Moodle penalty. Min: 0.00 Max: 10.00 Default: 1.00
    FirearmMoodleMultiplier = 1.0,
    -- Multiplier for the effects of weather (wind, rain and fog) on hit chance. 0 disables weather effect. Min: 0.00 Max: 10.00 Default: 1.00
    FirearmWeatherMultiplier = 1.0,
    -- Enable to have headgear like welding masks affect hit chance
    FirearmHeadGearEffect = true,
    -- Chance to turn a dirt floor into a clay floor. Applies to lakes. Min: 0.00 Max: 1.00 Default: 0.05
    ClayLakeChance = 0.05,
    -- Chance to turn a dirt floor into a clay floor. Applies to rivers. Min: 0.00 Max: 1.00 Default: 0.05
    ClayRiverChance = 0.05,
    -- Min: 1 Max: 100 Default: 20
    GeneratorTileRange = 20,
    -- How many levels both above and below a generator it can provide with electricity. Min: 1 Max: 15 Default: 3
    GeneratorVerticalPowerRange = 3,
    Basement = {
        -- How frequently basements spawn at random locations. Default = Sometimes
        -- 1 = Never
        -- 2 = Extremely Rare
        -- 3 = Rare
        -- 4 = Sometimes
        -- 5 = Often
        -- 6 = Very Often
        -- 7 = Always
        SpawnFrequency = 4,
    },
    Map = {
        -- If enabled, a mini-map window will be available.
        AllowMiniMap = false,
        -- If enabled, the world map can be accessed.
        AllowWorldMap = true,
        -- If enabled, the world map will be completely filled in on starting the game.
        MapAllKnown = false,
        -- If enabled, maps can\'t be read unless there\'s a source of light available.
        MapNeedsLight = true,
    },
    ZombieLore = {
        -- How fast zombies move. Default = Random
        -- 1 = Sprinters
        -- 2 = Fast Shamblers
        -- 3 = Shamblers
        -- 4 = Random
        Speed = 2,
        -- If Random Speed is enabled, this controls what percentage of zombies are Sprinters. Check the "Advanced" box below to use a custom percentage. Min: 0 Max: 100 Default: 0
        SprinterPercentage = 0,
        -- The damage zombies inflict per attack. Default = Normal
        -- 1 = Superhuman
        -- 2 = Normal
        -- 3 = Weak
        -- 4 = Random
        Strength = 2,
        -- The difficulty of killing a zombie. Default = Random
        -- 1 = Tough
        -- 2 = Normal
        -- 3 = Fragile
        -- 4 = Random
        Toughness = 2,
        -- How the Knox Virus spreads. Default = Blood and Saliva
        -- 1 = Blood and Saliva
        -- 2 = Saliva Only
        -- 3 = Everyone\'s Infected
        -- 4 = None
        Transmission = 2,
        -- How quickly the infection takes effect. Default = 2-3 Days
        -- 1 = Instant
        -- 2 = 0-30 Seconds
        -- 3 = 0-1 Minutes
        -- 4 = 0-12 Hours
        -- 5 = 2-3 Days
        -- 6 = 1-2 Weeks
        -- 7 = Never
        Mortality = 5,
        -- How quickly infected corpses rise as zombies. Default = 0-1 Minutes
        -- 1 = Instant
        -- 2 = 0-30 Seconds
        -- 3 = 0-1 Minutes
        -- 4 = 0-12 Hours
        -- 5 = 2-3 Days
        -- 6 = 1-2 Weeks
        Reanimate = 3,
        -- Zombie intelligence. Default = Basic Navigation
        -- 1 = Navigate and Use Doors
        -- 2 = Navigate
        -- 3 = Basic Navigation
        -- 4 = Random
        Cognition = 3,
        -- Min: 0 Max: 100 Default: 0
        DoorOpeningPercentage = 0,
        -- How often zombies can crawl under parked vehicles. Default = Often
        -- 1 = Crawlers Only
        -- 2 = Extremely Rare
        -- 3 = Rare
        -- 4 = Sometimes
        -- 5 = Often
        -- 6 = Very Often
        -- 7 = Always
        CrawlUnderVehicle = 4,
        -- How long zombies remember a player after seeing or hearing them. Default = Normal
        -- 1 = Long
        -- 2 = Normal
        -- 3 = Short
        -- 4 = None
        -- 5 = Random
        -- 6 = Random between Normal and None
        Memory = 2,
        -- Zombie vision radius. Default = Random between Normal and Poor
        -- 1 = Eagle
        -- 2 = Normal
        -- 3 = Poor
        -- 4 = Random
        -- 5 = Random between Normal and Poor
        Sight = 3,
        -- Zombie hearing radius. Default = Random between Normal and Poor
        -- 1 = Pinpoint
        -- 2 = Normal
        -- 3 = Poor
        -- 4 = Random
        -- 5 = Random between Normal and Poor
        Hearing = 2,
        -- Activates the new advanced stealth mechanics, which allows you to hide from zombies behind cars, takes traits and weather into account, and much more.
        SpottedLogic = true,
        -- If zombies that have not seen/heard player can attack doors and constructions while roaming.
        ThumpNoChasing = false,
        -- If zombies can destroy player constructions and defenses.
        ThumpOnConstruction = true,
        -- Whether zombies are more "active" during the day or night.  "Active" zombies will use the speed set in the "Speed" setting.  "Inactive" zombies will be slower, and tend not to give chase. Default = Both
        -- 1 = Both
        -- 2 = Night
        -- 3 = Day
        ActiveOnly = 1,
        -- If zombies trigger house alarms when breaking through windows or doors.
        TriggerHouseAlarm = true,
        -- If multiple attacking zombies can drag you down and kill you.  Dependent on zombie strength.
        ZombiesDragDown = true,
        -- If crawler zombies beside a player contribute to the chance of being dragged down and killed by a group of zombies.
        ZombiesCrawlersDragDown = false,
        -- If zombies have a chance to lunge at you after climbing over a fence or through a window if you\'re too close.
        ZombiesFenceLunge = true,
        -- Serves as a multiplier when determining the effectiveness of armor worn by zombies. Min: 0.00 Max: 100.00 Default: 2.00
        ZombiesArmorFactor = 2.0,
        -- The maximum defense percentage that any worn protective garments can provide to a zombie. Min: 0 Max: 100 Default: 85
        ZombiesMaxDefense = 85,
        -- Percentage chance of having a random attached weapon. Min: 0 Max: 100 Default: 6
        ChanceOfAttachedWeapon = 6,
        -- How much damage zombies take when falling from height. Min: 0.00 Max: 100.00 Default: 1.00
        ZombiesFallDamage = 1.0,
        -- Whether some dead-looking zombies will reanimate and attack the player. Default = World Zombies
        -- 1 = World Zombies
        -- 2 = World and Combat Zombies
        -- 3 = Never
        DisableFakeDead = 1,
        -- Zombies will not spawn where players spawn. Default = Inside the building and around it
        -- 1 = Inside the building and around it
        -- 2 = Inside the building
        -- 3 = Inside the room
        -- 4 = Zombies can spawn anywhere
        PlayerSpawnZombieRemoval = 1,
        -- How many zombies it takes to damage a tall fence. Min: -1 Max: 100 Default: 25
        FenceThumpersRequired = 25,
        -- How quickly zombies damage tall fences. Min: 0.01 Max: 100.00 Default: 1.00
        FenceDamageMultiplier = 1.0,
    },
    ZombieConfig = {
        -- Set by the "Zombie Count" population option, or by a custom number here. Insane = 2.5, Very High = 1.6, High = 1.2, Normal = 0.65, Low = 0.15, None = 0.0. Min: 0.00 Max: 4.00 Default: 0.65
        PopulationMultiplier = 1.0,
        -- A multiplier for the desired zombie population at the start of the game. Insane = 3.0, Very High = 2.0, High = 1.5, Normal = 1.0, Low = 0.5, None = 0.0. Min: 0.00 Max: 4.00 Default: 1.00
        PopulationStartMultiplier = 1.0,
        -- A multiplier for the desired zombie population on the peak day. Insane = 3.0, Very High = 2.0, High = 1.5, Normal = 1.0, Low = 0.5, None = 0.0. Min: 0.00 Max: 4.00 Default: 1.50
        PopulationPeakMultiplier = 1.5,
        -- The day when the population reaches its peak. Min: 1 Max: 365 Default: 28
        PopulationPeakDay = 28,
        -- The number of hours that must pass before zombies may respawn in a cell. If 0, spawning is disabled. Min: 0.00 Max: 8760.00 Default: 0.00
        RespawnHours = 0.0,
        -- The number of hours that a chunk must be unseen before zombies may respawn in it. Min: 0.00 Max: 8760.00 Default: 0.00
        RespawnUnseenHours = 0.0,
        -- The fraction of a cell\'s desired population that may respawn every RespawnHours. Min: 0.00 Max: 1.00 Default: 0.00
        RespawnMultiplier = 0.0,
        -- The number of hours that must pass before zombies migrate  to empty parts of the same cell. If 0, migration is disabled. Min: 0.00 Max: 8760.00 Default: 12.00
        RedistributeHours = 12.0,
        -- The distance a zombie will try to walk towards the last sound it heard. Min: 10 Max: 1000 Default: 100
        FollowSoundDistance = 100,
        -- The size of groups real zombies form when idle. 0 means zombies don\'t form groups. Groups don\'t form inside buildings or forest zones. Min: 0 Max: 1000 Default: 20
        RallyGroupSize = 20,
        -- The amount, as a percentage, that zombie groups can vary in size from the default (both larger and smaller).   For example, at 50% variance with a default group size of 20, groups will vary in size from 10-30. Min: 0 Max: 100 Default: 50
        RallyGroupSizeVariance = 50,
        -- The distance real zombies travel to form groups when idle. Min: 5 Max: 50 Default: 20
        RallyTravelDistance = 20,
        -- The distance between zombie groups. Min: 5 Max: 25 Default: 15
        RallyGroupSeparation = 15,
        -- How close members of a zombie group stay to the group\'s "leader". Min: 1 Max: 10 Default: 3
        RallyGroupRadius = 3,
        -- Controls the maximum number of zombies tracked before cleanup occurs. 0 means zombies will not be cleaned up. The default value (300) is strongly recommended. Increasing this value or setting to 0 may cause severe performance problems. For troubleshooting and bug-report purposes, please reproduce any issue with the default setting before submitting a report. Min: 0 Max: 5000 Default: 300
        ZombiesCountBeforeDelete = 300,
    },
    MultiplierConfig = {
        -- The rate at which all skills level up. Min: 0.00 Max: 1000.00 Default: 1.00
        Global = 10.0,
        -- When enabled, all skills will use the Global Multiplier.
        GlobalToggle = true,
        -- Rate at which Fitness skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Fitness = 10.0,
        -- Rate at which Strength skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Strength = 10.0,
        -- Rate at which Sprinting skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Sprinting = 1.0,
        -- Rate at which Lightfooted skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Lightfoot = 1.0,
        -- Rate at which Nimble skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Nimble = 1.0,
        -- Rate at which Sneaking skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Sneak = 1.0,
        -- Rate at which Axe skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Axe = 1.0,
        -- Rate at which Long Blunt skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Blunt = 1.0,
        -- Rate at which Short Blunt skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        SmallBlunt = 1.0,
        -- Rate at which Long Blade skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        LongBlade = 1.0,
        -- Rate at which Short Blade skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        SmallBlade = 1.0,
        -- Rate at which Spear skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Spear = 1.0,
        -- Rate at which Maintenance skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Maintenance = 1.0,
        -- Rate at which Carpentry skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Woodwork = 1.0,
        -- Rate at which Cooking skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Cooking = 1.0,
        -- Rate at which Agriculture skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Farming = 1.0,
        -- Rate at which First Aid skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Doctor = 1.0,
        -- Rate at which Electrical skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Electricity = 1.0,
        -- Rate at which Welding skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        MetalWelding = 1.0,
        -- Rate at which Mechanics skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Mechanics = 1.0,
        -- Rate at which Tailoring skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Tailoring = 1.0,
        -- Rate at which Aiming skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Aiming = 1.0,
        -- Rate at which Reloading skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Reloading = 1.0,
        -- Rate at which Fishing skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Fishing = 1.0,
        -- Rate at which Trapping skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Trapping = 1.0,
        -- Rate at which Foraging skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        PlantScavenging = 1.0,
        -- Rate at which Knapping skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        FlintKnapping = 1.0,
        -- Rate at which Masonry skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Masonry = 1.0,
        -- Rate at which Pottery skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Pottery = 1.0,
        -- Rate at which Carving skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Carving = 1.0,
        -- Rate at which Animal Care skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Husbandry = 1.0,
        -- Rate at which Tracking skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Tracking = 1.0,
        -- Rate at which Blacksmithing skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Blacksmith = 1.0,
        -- Rate at which Butchering skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Butchering = 1.0,
        -- Rate at which Glassmaking skill levels up. Min: 0.00 Max: 1000.00 Default: 1.00
        Glassmaking = 1.0,
    },
    Plumbing = {
        -- Min: 0.00 Max: 0.10 Default: 0.01
        PumpFilterUsage = 0.007,
        -- Min: 0.00 Max: 0.01 Default: 0.00
        PumpEfficiencyLoss = 0.0012,
        -- Min: 6 Max: 96 Default: 12
        PumpMaxWater = 12,
    },
    DAMN = {
        AllowPro440Spawns = true,
        AllowDemonChildSpawns = false,
        AllowOinkerSpawns = true,
        AllowMrBusSpawns = true,
        AllowChonkerSpawns = true,
        AllowCashcowSpawns = true,
        AllowMcBoxySpawns = true,
    },
    FRUsedCars = {
        LowConPartsFall = true,
        PartFallsWithParent = true,
    },
    BackcountryATV = {
        -- Min: 0 Max: 200 Default: 100
        EngineVolume = 100,
        SpawnRate = 3,
        ColorWhite = true,
        ColorRed = true,
        ColorGreen = true,
        ColorBlue = true,
        ColorBlack = true,
        ColorYellow = true,
        ColorCamo = true,
        ColorPink = true,
    },
    BackcountryATVPack = {
        -- Min: 0 Max: 200 Default: 100
        EngineVolume = 100,
        SpawnRate = 3,
        SpawnHeavy = 3,
        SpawnQuadzilla = 3,
        SpawnRaptor = 3,
        SpawnCRF450 = 3,
        SpawnNXR = 3,
        SpawnRoadKing = 3,
        SpawnPolice = 3,
        SpawnInTowns = false,
        FlipQuad = true,
    },
    RSWaterCistern = {
        -- Min: 25 Max: 300 Default: 100
        PumpSpeedMultiplier = 100,
        -- Min: 25 Max: 500 Default: 200
        FuelTransferSpeedMultiplier = 200,
        -- Min: 0 Max: 300 Default: 100
        FilterDamageMultiplier = 100,
        AllowDrinkFromTank = true,
        AllowEmptyTank = true,
        ShowDetailedTooltips = true,
        AllowAnyFluidInWaterTank = false,
    },
    NepWrecks = {
        -- Min: 0 Max: 100 Default: 10
        FuelUsed = 5,
        NeedMask = true,
        -- Min: 0.00 Max: 100.00 Default: 1.00
        LootMult = 1.0,
        DebugMode = false,
    },
    rSemiTruck = {
        -- Min: 0.00 Max: 10.00 Default: 0.50
        MilSpawnMultiplier = 0.2,
        GuaranteedMilitarySpawns = true,
        MilitaryLootLevel = 4,
        CarTrailerSpawns = true,
        ContainerTrailerSpawns = true,
        ContainerSpawns = true,
    },
    MSW = {
        Slots = 3,
    },
    KnoxAntidote = {
        AntidoteRarity = 3,
        AdminSpawnOnly = false,
        SideEffectFatigue = false,
        SideEffectNausea = true,
        SideEffectDrunk = false,
        -- Min: 0 Max: 10 Default: 0
        RequiredFirstAidLevel = 0,
    },
}
';
        $spawnregionsRaw = 'function SpawnRegions()
	return {
		{ name = "Muldraugh, KY", file = "media/maps/Muldraugh, KY/spawnpoints.lua" },
		{ name = "West Point, KY", file = "media/maps/West Point, KY/spawnpoints.lua" },
		{ name = "Rosewood, KY", file = "media/maps/Rosewood, KY/spawnpoints.lua" },
		{ name = "Riverside, KY", file = "media/maps/Riverside, KY/spawnpoints.lua" },
		-- Uncomment the line below to add a custom spawnpoint for this server.
--		{ name = "Twiggy\'s Bar", serverfile = "servertest_spawnpoints.lua" },
	}
end
';
        $spawnpointsRaw = 'function SpawnPoints()
	return {
		unemployed = {
			{ worldX = 40, worldY = 22, posX = 67, posY = 201 }
		}
	}
end
';

        $spawnregionsRaw = str_replace('servertest_spawnpoints.lua', "{$saveName}_spawnpoints.lua", $spawnregionsRaw);

        return [
            'iniRaw' => $iniRaw,
            'sandboxRaw' => $sandboxRaw,
            'spawnregionsRaw' => $spawnregionsRaw,
            'spawnpointsRaw' => $spawnpointsRaw,
        ];
    }

    private function ensureRelativeDirectory(DaemonFileRepository $repo, string $relativeDir): void
    {
        $clean = trim($relativeDir, '/');
        if ($clean === '') {
            return;
        }

        $segments = explode('/', $clean);
        $parent = '/';

        foreach ($segments as $segment) {
            if ($segment === '') {
                continue;
            }
            try {
                $repo->createDirectory($segment, $parent);
            } catch (Throwable) {
                // Directory already exists
            }
            $parent = $parent === '/' ? $segment : "{$parent}/{$segment}";
        }
    }

    public function normalizeSandboxTypes(array $sandboxData, array $customTypes = []): array
    {
        $typeMap = ['VERSION' => 'int'];

        $inferDefaults = function (array $arr, string $prefix = '') use (&$inferDefaults, &$typeMap): void {
            foreach ($arr as $k => $v) {
                $path = $prefix === '' ? (string) $k : "{$prefix}.{$k}";
                if (is_array($v)) {
                    $inferDefaults($v, $path);
                } elseif (is_bool($v)) {
                    $typeMap[$path] = 'bool';
                } elseif (is_int($v)) {
                    $typeMap[$path] = 'int';
                } elseif (is_float($v)) {
                    $typeMap[$path] = 'float';
                } else {
                    $typeMap[$path] = 'string';
                }
            }
        };
        $inferDefaults($this->defaultB42SandboxVars());

        foreach ($this->getSandboxSchema() as $group) {
            foreach ($group['fields'] as $field) {
                $typeMap[$field['key']] = match ($field['type']) {
                    'bool' => 'bool',
                    'float' => 'float',
                    'int', 'select' => 'int',
                    default => 'string',
                };
            }
        }

        foreach ($customTypes as $path => $t) {
            if (!isset($typeMap[$path])) {
                $typeMap[$path] = $t;
            }
        }

        $castRecursive = function (array $arr, string $prefix = '') use (&$castRecursive, $typeMap): array {
            $out = [];
            foreach ($arr as $k => $v) {
                $path = $prefix === '' ? (string) $k : "{$prefix}.{$k}";
                if (is_array($v)) {
                    $out[$k] = $castRecursive($v, $path);
                } else {
                    $targetType = $typeMap[$path] ?? null;
                    $out[$k] = $this->castValue($v, $targetType);
                }
            }
            return $out;
        };

        return $castRecursive($sandboxData);
    }

    private function castValue(mixed $value, ?string $targetType): mixed
    {
        if ($targetType === 'bool') {
            if (is_bool($value)) {
                return $value;
            }
            $str = strtolower(trim((string) $value));
            return in_array($str, ['1', 'true', 'yes', 'on'], true);
        }

        if ($targetType === 'int') {
            return (int) round((float) $value);
        }

        if ($targetType === 'float') {
            return (float) $value;
        }

        if ($targetType === 'string') {
            return (string) $value;
        }

        if (is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        $str = trim((string) $value);
        if ($str === 'true') {
            return true;
        }
        if ($str === 'false') {
            return false;
        }
        if (is_numeric($str)) {
            return str_contains($str, '.') ? (float) $str : (int) $str;
        }

        return (string) $value;
    }

    public function parseIni(string $raw): array
    {
        $data = [];
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || str_starts_with($trimmed, ';')) {
                continue;
            }
            $eqPos = strpos($line, '=');
            if ($eqPos === false) {
                continue;
            }
            $key = trim(substr($line, 0, $eqPos));
            $val = trim(substr($line, $eqPos + 1));
            if ($key !== '') {
                $data[$key] = $val;
            }
        }

        return $data;
    }

    public function serializeIni(array $data, string $existingRaw = ''): string
    {
        $writtenKeys = [];
        $outLines = [];

        if ($existingRaw !== '') {
            $lines = preg_split('/\r\n|\r|\n/', $existingRaw) ?: [];
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#') || str_starts_with($trimmed, ';') || !str_contains($line, '=')) {
                    $outLines[] = $line;
                    continue;
                }

                $eqPos = strpos($line, '=');
                $key = trim(substr($line, 0, $eqPos));

                if (array_key_exists($key, $data)) {
                    $outLines[] = "{$key}={$data[$key]}";
                    $writtenKeys[$key] = true;
                } else {
                    $outLines[] = $line;
                }
            }
        }

        foreach ($data as $key => $val) {
            if (!isset($writtenKeys[$key])) {
                $outLines[] = "{$key}={$val}";
            }
        }

        return implode("\n", $outLines) . "\n";
    }

    public function sanitizeSaveName(string $name): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_\-.]/', '_', trim($name));
        return $clean !== '' ? $clean : 'Pelican';
    }

    public function sanitizeServerLuaFilename(string $filename): string
    {
        $base = basename(str_replace('\\', '/', trim($filename)));
        $base = str_replace(['/', '\\', '..'], '', $base);
        $clean = preg_replace('/[^A-Za-z0-9_\-.]/', '_', $base) ?? '';
        $clean = ltrim($clean, '.');
        if (str_ends_with(strtolower($clean), '.lua')) {
            $clean = substr($clean, 0, -4);
        }
        $clean = trim($clean, '._');

        return ($clean !== '' ? $clean : 'custom_spawnpoints') . '.lua';
    }

    private function readFileOrEmpty(DaemonFileRepository $repo, string $path): string
    {
        try {
            return $repo->getContent($path);
        } catch (Throwable) {
            return '';
        }
    }

    public function applyB42Preset(array $current, string $preset): array
    {
        if ($preset === 'default') {
            return $this->defaultB42SandboxVars();
        }

        if ($preset === 'goobers') {
            $goobers = $this->getGoobersPreset('Goobers');
            $parsed = $this->luaSerializer->parseSandboxVars($goobers['sandboxRaw']);
            return $this->normalizeSandboxTypes($parsed);
        }

        $vars = array_replace_recursive($this->defaultB42SandboxVars(), $current);

        return match ($preset) {
            'apocalypse' => array_replace_recursive($vars, [
                'Zombies' => 4,
                'MultiHitZombies' => false,
                'ZombieLore' => ['Speed' => 2, 'Strength' => 2, 'Toughness' => 2, 'Transmission' => 1, 'ZombiesDragDown' => true],
                'ZombieConfig' => ['PopulationMultiplier' => 0.65, 'PopulationStartMultiplier' => 1.0, 'PopulationPeakMultiplier' => 1.5],
                'FoodLootNew' => 0.8,
                'WeaponLootNew' => 0.6,
                'RangedWeaponLootNew' => 0.6,
                'AmmoLootNew' => 0.6,
            ]),
            'survivor' => array_replace_recursive($vars, [
                'Zombies' => 4,
                'MultiHitZombies' => true,
                'ZombieLore' => ['Speed' => 2, 'Strength' => 2, 'Toughness' => 3, 'Transmission' => 1, 'ZombiesDragDown' => false],
                'ZombieConfig' => ['PopulationMultiplier' => 0.55, 'PopulationStartMultiplier' => 0.8, 'PopulationPeakMultiplier' => 1.2],
                'FoodLootNew' => 1.0,
                'WeaponLootNew' => 1.0,
                'RangedWeaponLootNew' => 1.0,
                'AmmoLootNew' => 1.0,
            ]),
            'builder' => array_replace_recursive($vars, [
                'Zombies' => 5,
                'MultiHitZombies' => true,
                'ZombieLore' => ['Speed' => 3, 'Strength' => 3, 'Toughness' => 3, 'Transmission' => 2, 'ZombiesDragDown' => false],
                'ZombieConfig' => ['PopulationMultiplier' => 0.25, 'PopulationStartMultiplier' => 0.35, 'PopulationPeakMultiplier' => 0.6],
                'FoodLootNew' => 2.0,
                'WeaponLootNew' => 2.0,
                'MaterialLootNew' => 2.0,
                'ToolLootNew' => 2.0,
            ]),
            'sprinters' => array_replace_recursive($vars, [
                'Zombies' => 3,
                'MultiHitZombies' => false,
                'ZombieLore' => ['Speed' => 1, 'Strength' => 1, 'Toughness' => 1, 'Transmission' => 1, 'Cognition' => 1, 'ZombiesDragDown' => true],
                'ZombieConfig' => ['PopulationMultiplier' => 1.2, 'PopulationStartMultiplier' => 1.0, 'PopulationPeakMultiplier' => 2.0],
                'FoodLootNew' => 0.4,
                'WeaponLootNew' => 0.4,
                'AmmoLootNew' => 0.4,
            ]),
            default => $vars,
        };
    }

    public function resolveSandboxPresetsDir(?string $serverDir = null): string
    {
        $dir = trim((string) ($serverDir ?? self::DEFAULT_SERVER_DIR), '/');
        $parent = dirname($dir);
        return ($parent === '.' || $parent === '') ? 'Sandbox Presets' : "{$parent}/Sandbox Presets";
    }

    /**
     * @return array<int, string>
     */
    public function listSandboxPresets(Server $server, ?string $serverDir = null): array
    {
        $repo = $this->fileRepository->setServer($server);
        $presetDir = $this->resolveSandboxPresetsDir($serverDir);

        try {
            $entries = $repo->getDirectory($presetDir);
        } catch (Throwable) {
            return [];
        }

        $presets = [];
        foreach ($entries as $entry) {
            $name = is_array($entry) ? ($entry['name'] ?? '') : ($entry->name ?? '');
            $isFile = is_array($entry) ? ($entry['file'] ?? true) : ($entry->file ?? true);
            if ($isFile && str_ends_with($name, '.lua')) {
                $presets[] = substr($name, 0, -4);
            }
        }

        sort($presets, SORT_NATURAL | SORT_FLAG_CASE);
        return $presets;
    }

    public function saveSandboxPreset(
        Server $server,
        string $presetName,
        array $sandboxData,
        array $customTypes = [],
        ?string $serverDir = null
    ): string {
        $repo = $this->fileRepository->setServer($server);
        $presetDir = $this->resolveSandboxPresetsDir($serverDir);
        $safeName = $this->sanitizeSaveName($presetName);

        $this->ensureRelativeDirectory($repo, $presetDir);
        $normalized = $this->normalizeSandboxTypes($sandboxData, $customTypes);
        $repo->putContent("{$presetDir}/{$safeName}.lua", $this->luaSerializer->serializeSandboxVars($normalized));

        return $safeName;
    }

    public function loadSandboxPreset(Server $server, string $presetName, ?string $serverDir = null): array
    {
        $repo = $this->fileRepository->setServer($server);
        $presetDir = $this->resolveSandboxPresetsDir($serverDir);
        $safeName = $this->sanitizeSaveName($presetName);

        $raw = $this->readFileOrEmpty($repo, "{$presetDir}/{$safeName}.lua");
        if ($raw === '') {
            return [];
        }

        $parsed = $this->luaSerializer->parseSandboxVars($raw);
        return !empty($parsed) ? $this->normalizeSandboxTypes($parsed) : [];
    }

    public function deleteSandboxPreset(Server $server, string $presetName, ?string $serverDir = null): void
    {
        $repo = $this->fileRepository->setServer($server);
        $presetDir = $this->resolveSandboxPresetsDir($serverDir);
        $safeName = $this->sanitizeSaveName($presetName);

        if (method_exists($repo, 'deleteFiles')) {
            $repo->deleteFiles($presetDir, ["{$safeName}.lua"]);
        }
    }

    public function defaultB42Ini(string $saveName): array
    {
        return [
            'PVP' => 'true',
            'PVPLogToolChat' => 'true',
            'PVPLogToolFile' => 'true',
            'PauseEmpty' => 'true',
            'GlobalChat' => 'true',
            'ChatStreams' => 's,r,a,w,y,sh,f,all',
            'Open' => 'true',
            'ServerWelcomeMessage' => 'Welcome to Project Zomboid Build 42! <LINE> <LINE> Type /help for commands.',
            'DisplayUserName' => 'true',
            'ShowFirstAndLastName' => 'false',
            'SpawnPoint' => '0,0,0',
            'SafetySystem' => 'true',
            'ShowSafety' => 'true',
            'SafetyToggleTimer' => '2',
            'SafetyCooldownTimer' => '3',
            'SafetyDisconnectDelay' => '60',
            'SpawnItems' => '',
            'DefaultPort' => '16261',
            'UDPPort' => '16262',
            'ResetID' => (string) random_int(100000000, 999999999),
            'Mods' => '',
            'Map' => 'Muldraugh, KY',
            'DoLuaChecksum' => 'true',
            'DenyLoginOnOverloadedServer' => 'true',
            'Public' => 'true',
            'PublicName' => "PZ B42 - {$saveName}",
            'PublicDescription' => 'Hosted on Pelican Panel',
            'MaxPlayers' => '16',
            'PingLimit' => '0',
            'SafehousePreventsLootRespawn' => 'true',
            'DropOffWhiteListAfterDeath' => 'false',
            'NoFire' => 'false',
            'AnnounceDeath' => 'false',
            'AnnounceAnimalDeath' => 'false',
            'SaveWorldEveryMinutes' => '15',
            'PlayerSafehouse' => 'true',
            'AdminSafehouse' => 'false',
            'SafehouseAllowTrepass' => 'true',
            'SafehouseAllowFire' => 'true',
            'SafehouseAllowLoot' => 'true',
            'SafehouseAllowRespawn' => 'true',
            'SafehouseDaySurvivedToClaim' => '0',
            'SafeHouseRemovalTime' => '144',
            'SafehouseAllowNonResidential' => 'false',
            'DisableSafehouseWhenOwnerConnected' => 'false',
            'AllowDestructionBySledgehammer' => 'true',
            'SledgehammerOnlyInSafehouse' => 'false',
            'ServerPlayerID' => (string) random_int(100000000, 999999999),
            'RCONPort' => '27015',
            'RCONPassword' => '',
            'DiscordEnable' => 'false',
            'DiscordToken' => '',
            'DiscordChatChannel' => '',
            'DiscordLogChannel' => '',
            'DiscordCommandChannel' => '',
            'Password' => '',
            'MaxAccountsPerUser' => '0',
            'AllowCoop' => 'true',
            'SleepAllowed' => 'false',
            'SleepNeeded' => 'false',
            'KnockedDownAllowed' => 'true',
            'SneakModeHideFromOtherPlayers' => 'true',
            'WorkshopItems' => '',
            'SteamScoreboard' => 'true',
            'SteamVAC' => 'true',
            'UPnP' => 'false',
            'VoiceEnable' => 'true',
            'VoiceMinDistance' => '10.0',
            'VoiceMaxDistance' => '100.0',
            'Voice3D' => 'true',
            'SpeedLimit' => '70.0',
            'LoginQueueEnabled' => 'false',
            'LoginQueueConnectTimeout' => '60',
            'PlayerBumpPlayer' => 'false',
            'Faction' => 'true',
            'FactionDaySurvivedToCreate' => '0',
            'FactionPlayersRequiredForTag' => '1',
            'MapRemotePlayerVisibility' => '1',
            'BackupsCount' => '5',
            'BackupsOnStart' => 'true',
            'BackupsOnVersionChange' => 'true',
            'BackupsPeriod' => '0',
            'AntiCheatSafety' => '2',
            'AntiCheatSpeed' => '2',
            'AntiCheatNoClip' => '2',
            'AntiCheatHit' => '2',
            'AntiCheatPacketException' => '2',
            'AntiCheatPermission' => '2',
            'AntiCheatXP' => '2',
            'AntiCheatSafeHouse' => '2',
            'AntiCheatPlayer' => '2',
            'AntiCheatChecksum' => '2',
        ];
    }

    /**
     * Official Vanilla Build 42 Spawn Regions (with Echo Creek available in dropdown presets).
     */
    public function defaultB42SpawnRegions(): array
    {
        return [
            ['name' => 'Muldraugh, KY', 'type' => 'file', 'path' => 'media/maps/Muldraugh, KY/spawnpoints.lua'],
            ['name' => 'West Point, KY', 'type' => 'file', 'path' => 'media/maps/West Point, KY/spawnpoints.lua'],
            ['name' => 'Rosewood, KY', 'type' => 'file', 'path' => 'media/maps/Rosewood, KY/spawnpoints.lua'],
            ['name' => 'Riverside, KY', 'type' => 'file', 'path' => 'media/maps/Riverside, KY/spawnpoints.lua'],
        ];
    }

    public function defaultB42SandboxVars(): array
    {
        return [
            'VERSION' => 6,
            'Zombies' => 4,
            'Distribution' => 1,
            'ZombieVoronoiNoise' => true,
            'ZombieRespawn' => 4,
            'ZombieMigrate' => true,
            'DayLength' => 4,
            'StartYear' => 1,
            'StartMonth' => 7,
            'StartDay' => 9,
            'StartTime' => 2,
            'DayNightCycle' => 1,
            'ClimateCycle' => 1,
            'FogCycle' => 1,
            'WaterShut' => 2,
            'ElecShut' => 2,
            'AlarmDecay' => 2,
            'WaterShutModifier' => 14,
            'ElecShutModifier' => 14,
            'AlarmDecayModifier' => 14,
            'FoodLootNew' => 0.8,
            'LiteratureLootNew' => 0.6,
            'SkillBookLoot' => 0.6,
            'RecipeResourceLoot' => 0.6,
            'MedicalLootNew' => 0.6,
            'SurvivalGearsLootNew' => 0.6,
            'CannedFoodLootNew' => 0.6,
            'WeaponLootNew' => 0.6,
            'RangedWeaponLootNew' => 0.6,
            'AmmoLootNew' => 0.6,
            'MechanicsLootNew' => 0.6,
            'OtherLootNew' => 0.8,
            'ClothingLootNew' => 0.6,
            'ContainerLootNew' => 0.6,
            'KeyLootNew' => 0.4,
            'MediaLootNew' => 0.6,
            'MementoLootNew' => 0.6,
            'CookwareLootNew' => 0.6,
            'MaterialLootNew' => 0.6,
            'FarmingLootNew' => 0.6,
            'ToolLootNew' => 0.6,
            'RollsMultiplier' => 1.0,
            'LootItemRemovalList' => '',
            'RemoveStoryLoot' => false,
            'RemoveZombieLoot' => false,
            'ZombiePopLootEffect' => 0,
            'InsaneLootFactor' => 0.05,
            'ExtremeLootFactor' => 0.2,
            'RareLootFactor' => 0.6,
            'NormalLootFactor' => 1.0,
            'CommonLootFactor' => 2.0,
            'AbundantLootFactor' => 3.0,
            'Temperature' => 3,
            'Rain' => 3,
            'ErosionSpeed' => 4,
            'ErosionDays' => 0,
            'Farming' => 3,
            'CompostTime' => 2,
            'StatsDecrease' => 3,
            'NatureAbundance' => 3,
            'Alarm' => 4,
            'LockedHouses' => 6,
            'StarterKit' => false,
            'Nutrition' => true,
            'FoodRotSpeed' => 3,
            'FridgeFactor' => 3,
            'SeenHoursPreventLootRespawn' => 0,
            'HoursForLootRespawn' => 0,
            'MaxItemsForLootRespawn' => 5,
            'ConstructionPreventsLootRespawn' => true,
            'WorldItemRemovalList' => 'Base.Hat, Base.Glasses, Base.Maggots, Base.Slug, Base.Slug2, Base.Snail, Base.Worm, Base.Dung_Mouse, Base.Dung_Rat',
            'HoursForWorldItemRemoval' => 24.0,
            'ItemRemovalListBlacklistToggle' => false,
            'TimeSinceApo' => 1,
            'PlantResilience' => 3,
            'PlantAbundance' => 3,
            'EndRegen' => 3,
            'Helicopter' => 2,
            'MetaEvent' => 2,
            'SleepingEvent' => 1,
            'GeneratorFuelConsumption' => 0.1,
            'GeneratorSpawning' => 4,
            'AnnotatedMapChance' => 4,
            'CharacterFreePoints' => 0,
            'ConstructionBonusPoints' => 3,
            'NightDarkness' => 3,
            'NightLength' => 3,
            'BoneFracture' => true,
            'InjurySeverity' => 2,
            'HoursForCorpseRemoval' => 216.0,
            'DecayingCorpseHealthImpact' => 3,
            'ZombieHealthImpact' => false,
            'BloodLevel' => 3,
            'ClothingDegradation' => 3,
            'FireSpread' => true,
            'DaysForRottenFoodRemoval' => -1,
            'AllowExteriorGenerator' => true,
            'MaxFogIntensity' => 1,
            'MaxRainFxIntensity' => 1,
            'EnableSnowOnGround' => true,
            'AttackBlockMovements' => true,
            'SurvivorHouseChance' => 3,
            'VehicleStoryChance' => 3,
            'ZoneStoryChance' => 3,
            'AllClothesUnlocked' => false,
            'EnableTaintedWaterText' => true,
            'EnableVehicles' => true,
            'CarSpawnRate' => 3,
            'ZombieAttractionMultiplier' => 1.0,
            'VehicleEasyUse' => false,
            'InitialGas' => 2,
            'FuelStationGasInfinite' => false,
            'FuelStationGasMin' => 0.0,
            'FuelStationGasMax' => 0.8,
            'FuelStationGasEmptyChance' => 20,
            'LockedCar' => 3,
            'CarGasConsumption' => 1.0,
            'CarGeneralCondition' => 3,
            'CarDamageOnImpact' => 3,
            'DamageToPlayerFromHitByACar' => 1,
            'TrafficJam' => true,
            'CarAlarm' => 3,
            'PlayerDamageFromCrash' => true,
            'SirenShutoffHours' => 0.0,
            'ChanceHasGas' => 2,
            'RecentlySurvivorVehicles' => 2,
            'MultiHitZombies' => false,
            'RearVulnerability' => 3,
            'SirenEffectsZombies' => true,
            'AnimalStatsModifier' => 4,
            'AnimalMetaStatsModifier' => 4,
            'AnimalPregnancyTime' => 2,
            'AnimalAgeModifier' => 3,
            'AnimalMilkIncModifier' => 3,
            'AnimalWoolIncModifier' => 3,
            'AnimalRanchChance' => 5,
            'AnimalGrassRegrowTime' => 240,
            'AnimalMetaPredator' => false,
            'AnimalMatingSeason' => true,
            'AnimalEggHatch' => 3,
            'AnimalSoundAttractZombies' => true,
            'AnimalTrackChance' => 4,
            'AnimalPathChance' => 4,
            'MaximumRatIndex' => 25,
            'DaysUntilMaximumRatIndex' => 90,
            'MetaKnowledge' => 3,
            'SeeNotLearntRecipe' => false,
            'MaximumLootedBuildingRooms' => 50,
            'EnablePoisoning' => 1,
            'MaggotSpawn' => 1,
            'LightBulbLifespan' => 2.0,
            'FishAbundance' => 2,
            'LevelForMediaXPCutoff' => 3,
            'LevelForDismantleXPCutoff' => 0,
            'BloodSplatLifespanDays' => 0,
            'LiteratureCooldown' => 45,
            'NegativeTraitsPenalty' => 1,
            'MinutesPerPage' => 2.0,
            'KillInsideCrops' => true,
            'PlantGrowingSeasons' => true,
            'PlaceDirtAboveground' => false,
            'FarmingSpeedNew' => 1.0,
            'FarmingAmountNew' => 1.0,
            'MaximumLooted' => 25,
            'DaysUntilMaximumLooted' => 90,
            'RuralLooted' => 0.5,
            'MaximumDiminishedLoot' => 20,
            'DaysUntilMaximumDiminishedLoot' => 3650,
            'MuscleStrainFactor' => 0.7,
            'DiscomfortFactor' => 0.8,
            'WoundInfectionFactor' => 1.0,
            'NoBlackClothes' => true,
            'EasyClimbing' => false,
            'MaximumFireFuelHours' => 8,
            'FirearmUseDamageChance' => 2,
            'FirearmNoiseMultiplier' => 1.0,
            'FirearmJamMultiplier' => 1.0,
            'FirearmMoodleMultiplier' => 1.0,
            'FirearmWeatherMultiplier' => 1.0,
            'FirearmHeadGearEffect' => true,
            'ClayLakeChance' => 0.05,
            'ClayRiverChance' => 0.05,
            'GeneratorTileRange' => 20,
            'GeneratorVerticalPowerRange' => 3,
            'Basement' => [
                'SpawnFrequency' => 4,
            ],
            'Map' => [
                'AllowMiniMap' => false,
                'AllowWorldMap' => true,
                'MapAllKnown' => false,
                'MapNeedsLight' => true,
            ],
            'ZombieLore' => [
                'Speed' => 2,
                'SprinterPercentage' => 0,
                'Strength' => 2,
                'Toughness' => 2,
                'Transmission' => 1,
                'Mortality' => 5,
                'Reanimate' => 3,
                'Cognition' => 3,
                'DoorOpeningPercentage' => 0,
                'CrawlUnderVehicle' => 5,
                'Memory' => 2,
                'Sight' => 2,
                'Hearing' => 2,
                'SpottedLogic' => true,
                'ThumpNoChasing' => false,
                'ThumpOnConstruction' => true,
                'ActiveOnly' => 1,
                'TriggerHouseAlarm' => false,
                'ZombiesDragDown' => true,
                'ZombiesCrawlersDragDown' => false,
                'ZombiesFenceLunge' => true,
                'ZombiesArmorFactor' => 2.0,
                'ZombiesMaxDefense' => 85,
                'ChanceOfAttachedWeapon' => 6,
                'ZombiesFallDamage' => 1.0,
                'DisableFakeDead' => 1,
                'PlayerSpawnZombieRemoval' => 1,
                'FenceThumpersRequired' => 25,
                'FenceDamageMultiplier' => 1.0,
            ],
            'ZombieConfig' => [
                'PopulationMultiplier' => 0.65,
                'PopulationStartMultiplier' => 1.0,
                'PopulationPeakMultiplier' => 1.5,
                'PopulationPeakDay' => 28,
                'RespawnHours' => 0.0,
                'RespawnUnseenHours' => 0.0,
                'RespawnMultiplier' => 0.0,
                'RedistributeHours' => 12.0,
                'FollowSoundDistance' => 100,
                'RallyGroupSize' => 20,
                'RallyGroupSizeVariance' => 50,
                'RallyTravelDistance' => 20,
                'RallyGroupSeparation' => 15,
                'RallyGroupRadius' => 3,
                'ZombiesCountBeforeDelete' => 300,
            ],
            'MultiplierConfig' => [
                'Global' => 1.0,
                'GlobalToggle' => true,
                'Fitness' => 1.0,
                'Strength' => 1.0,
                'Sprinting' => 1.0,
                'Lightfoot' => 1.0,
                'Nimble' => 1.0,
                'Sneak' => 1.0,
                'Axe' => 1.0,
                'Blunt' => 1.0,
                'SmallBlunt' => 1.0,
                'LongBlade' => 1.0,
                'SmallBlade' => 1.0,
                'Spear' => 1.0,
                'Maintenance' => 1.0,
                'Woodwork' => 1.0,
                'Cooking' => 1.0,
                'Farming' => 1.0,
                'Doctor' => 1.0,
                'Electricity' => 1.0,
                'MetalWelding' => 1.0,
                'Mechanics' => 1.0,
                'Tailoring' => 1.0,
                'Aiming' => 1.0,
                'Reloading' => 1.0,
                'Fishing' => 1.0,
                'Trapping' => 1.0,
                'PlantScavenging' => 1.0,
                'FlintKnapping' => 1.0,
                'Masonry' => 1.0,
                'Pottery' => 1.0,
                'Carving' => 1.0,
                'Husbandry' => 1.0,
                'Tracking' => 1.0,
                'Blacksmith' => 1.0,
                'Butchering' => 1.0,
                'Glassmaking' => 1.0,
            ],
        ];
    }

    /**
     * Comprehensive Build 42 Knox County town & landmark presets with exact tile & cell coordinates.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getLocationPresets(): array
    {
        if (self::$locationPresetsCache !== null) {
            return self::$locationPresetsCache;
        }

        return self::$locationPresetsCache = [
            // Vanilla & Build 42 Towns (Spawn Regions)
            ['id' => 'town:Muldraugh, KY', 'category' => 'Towns & Regions', 'kind' => 'region', 'name' => 'Muldraugh, KY', 'town' => 'Muldraugh', 'folder' => 'Muldraugh, KY', 'x' => 10880, 'y' => 10040, 'z' => 0, 'path' => 'media/maps/Muldraugh, KY/spawnpoints.lua'],
            ['id' => 'town:West Point, KY', 'category' => 'Towns & Regions', 'kind' => 'region', 'name' => 'West Point, KY', 'town' => 'West Point', 'folder' => 'West Point, KY', 'x' => 11905, 'y' => 6880, 'z' => 0, 'path' => 'media/maps/West Point, KY/spawnpoints.lua'],
            ['id' => 'town:Rosewood, KY', 'category' => 'Towns & Regions', 'kind' => 'region', 'name' => 'Rosewood, KY', 'town' => 'Rosewood', 'folder' => 'Rosewood, KY', 'x' => 8130, 'y' => 11735, 'z' => 0, 'path' => 'media/maps/Rosewood, KY/spawnpoints.lua'],
            ['id' => 'town:Riverside, KY', 'category' => 'Towns & Regions', 'kind' => 'region', 'name' => 'Riverside, KY', 'town' => 'Riverside', 'folder' => 'Riverside, KY', 'x' => 6420, 'y' => 5265, 'z' => 0, 'path' => 'media/maps/Riverside, KY/spawnpoints.lua'],
            ['id' => 'town:Echo Creek, KY', 'category' => 'Build 42 Towns', 'kind' => 'region', 'name' => 'Echo Creek, KY (B42)', 'town' => 'Echo Creek', 'folder' => 'Echo Creek, KY', 'x' => 3565, 'y' => 10910, 'z' => 0, 'path' => 'media/maps/Echo Creek, KY/spawnpoints.lua'],
            ['id' => 'town:Irvington, KY', 'category' => 'Build 42 Towns', 'kind' => 'region', 'name' => 'Irvington, KY (B42)', 'town' => 'Irvington', 'folder' => 'Irvington, KY', 'x' => 2050, 'y' => 13550, 'z' => 0, 'path' => 'media/maps/Irvington, KY/spawnpoints.lua'],
            ['id' => 'town:Brandenburg, KY', 'category' => 'Build 42 Towns', 'kind' => 'region', 'name' => 'Brandenburg, KY (B42)', 'town' => 'Brandenburg', 'folder' => 'Brandenburg, KY', 'x' => 2080, 'y' => 5880, 'z' => 0, 'path' => 'media/maps/Brandenburg, KY/spawnpoints.lua'],
            ['id' => 'town:Ekron, KY', 'category' => 'Build 42 Towns', 'kind' => 'region', 'name' => 'Ekron, KY (B42)', 'town' => 'Ekron', 'folder' => 'Ekron, KY', 'x' => 720, 'y' => 9780, 'z' => 0, 'path' => 'media/maps/Ekron, KY/spawnpoints.lua'],

            // Rosewood Landmarks
            ['id' => 'coord:8130,11735,0:Rosewood Fire Station', 'category' => 'Rosewood', 'kind' => 'coord', 'name' => 'Rosewood — Fire Station', 'town' => 'Rosewood', 'folder' => '', 'x' => 8130, 'y' => 11735, 'z' => 0, 'path' => ''],
            ['id' => 'coord:8455,11738,0:Rosewood East Outskirts (Goobers)', 'category' => 'Rosewood', 'kind' => 'coord', 'name' => 'Rosewood — East Outskirts (Goobers Spawn)', 'town' => 'Rosewood', 'folder' => '', 'x' => 8455, 'y' => 11738, 'z' => 0, 'path' => ''],
            ['id' => 'coord:8075,11640,0:Rosewood Police & Main St', 'category' => 'Rosewood', 'kind' => 'coord', 'name' => 'Rosewood — Police Station & Main St', 'town' => 'Rosewood', 'folder' => '', 'x' => 8075, 'y' => 11640, 'z' => 0, 'path' => ''],
            ['id' => 'coord:8245,11850,0:Rosewood Construction Yard', 'category' => 'Rosewood', 'kind' => 'coord', 'name' => 'Rosewood — South Construction Yard', 'town' => 'Rosewood', 'folder' => '', 'x' => 8245, 'y' => 11850, 'z' => 0, 'path' => ''],
            ['id' => 'coord:7685,11875,0:Knox County Penitentiary', 'category' => 'Rosewood', 'kind' => 'coord', 'name' => 'Rosewood — Knox County Prison', 'town' => 'Rosewood', 'folder' => '', 'x' => 7685, 'y' => 11875, 'z' => 0, 'path' => ''],

            // Muldraugh & Central Landmarks
            ['id' => 'coord:10880,10040,0:Muldraugh Cortman Medical', 'category' => 'Muldraugh & Central', 'kind' => 'coord', 'name' => 'Muldraugh — Cortman Medical / Central', 'town' => 'Muldraugh', 'folder' => '', 'x' => 10880, 'y' => 10040, 'z' => 0, 'path' => ''],
            ['id' => 'coord:10615,9315,0:Muldraugh North Warehouses', 'category' => 'Muldraugh & Central', 'kind' => 'coord', 'name' => 'Muldraugh — North Warehouses & McCoy', 'town' => 'Muldraugh', 'folder' => '', 'x' => 10615, 'y' => 9315, 'z' => 0, 'path' => ''],
            ['id' => 'coord:10775,10550,0:Muldraugh Rusty Rifle', 'category' => 'Muldraugh & Central', 'kind' => 'coord', 'name' => 'Muldraugh — Rusty Rifle South', 'town' => 'Muldraugh', 'folder' => '', 'x' => 10775, 'y' => 10550, 'z' => 0, 'path' => ''],
            ['id' => 'coord:11580,8820,0:Dixie Crossroads Trailer Park', 'category' => 'Muldraugh & Central', 'kind' => 'coord', 'name' => 'Dixie — Crossroads Mobile Park', 'town' => 'Dixie', 'folder' => '', 'x' => 11580, 'y' => 8820, 'z' => 0, 'path' => ''],
            ['id' => 'coord:7235,8340,0:Fallas Lake Gas & Church', 'category' => 'Muldraugh & Central', 'kind' => 'coord', 'name' => 'Fallas Lake — Central Crossroads', 'town' => 'Fallas Lake', 'folder' => '', 'x' => 7235, 'y' => 8340, 'z' => 0, 'path' => ''],
            ['id' => 'coord:10040,12720,0:March Ridge Community Center', 'category' => 'Muldraugh & Central', 'kind' => 'coord', 'name' => 'March Ridge — Community Center', 'town' => 'March Ridge', 'folder' => '', 'x' => 10040, 'y' => 12720, 'z' => 0, 'path' => ''],

            // West Point & Valley Station
            ['id' => 'coord:11905,6880,0:West Point GigaMart', 'category' => 'West Point', 'kind' => 'coord', 'name' => 'West Point — Town Center & GigaMart', 'town' => 'West Point', 'folder' => '', 'x' => 11905, 'y' => 6880, 'z' => 0, 'path' => ''],
            ['id' => 'coord:12067,6801,0:West Point Twiggys Bar', 'category' => 'West Point', 'kind' => 'coord', 'name' => 'West Point — Twiggy\'s Bar & Gunshop', 'town' => 'West Point', 'folder' => '', 'x' => 12067, 'y' => 6801, 'z' => 0, 'path' => ''],
            ['id' => 'coord:10150,6630,0:West Point Three Lake Mansions', 'category' => 'West Point', 'kind' => 'coord', 'name' => 'West Point — Three Lakefront Mansions', 'town' => 'West Point', 'folder' => '', 'x' => 10150, 'y' => 6630, 'z' => 0, 'path' => ''],
            ['id' => 'coord:13930,5810,0:Grand Ohio Crossroads Mall', 'category' => 'West Point', 'kind' => 'coord', 'name' => 'Valley Station — Grand Ohio Mall', 'town' => 'Valley Station', 'folder' => '', 'x' => 13930, 'y' => 5810, 'z' => 0, 'path' => ''],

            // Riverside
            ['id' => 'coord:6420,5265,0:Riverside Riverfront Hotel', 'category' => 'Riverside', 'kind' => 'coord', 'name' => 'Riverside — Riverfront Hotel', 'town' => 'Riverside', 'folder' => '', 'x' => 6420, 'y' => 5265, 'z' => 0, 'path' => ''],
            ['id' => 'coord:6670,5510,0:Riverside Gated Community', 'category' => 'Riverside', 'kind' => 'coord', 'name' => 'Riverside — East Gated Community', 'town' => 'Riverside', 'folder' => '', 'x' => 6670, 'y' => 5510, 'z' => 0, 'path' => ''],

            // Build 42 Expansion Locations
            ['id' => 'coord:3565,10910,0:Echo Creek Diner & Gas', 'category' => 'Build 42 Landmarks', 'kind' => 'coord', 'name' => 'Echo Creek — Diner & Bridge (B42)', 'town' => 'Echo Creek', 'folder' => '', 'x' => 3565, 'y' => 10910, 'z' => 0, 'path' => ''],
            ['id' => 'coord:2050,13550,0:Irvington Town & Speedway', 'category' => 'Build 42 Landmarks', 'kind' => 'coord', 'name' => 'Irvington — Town Center & Speedway (B42)', 'town' => 'Irvington', 'folder' => '', 'x' => 2050, 'y' => 13550, 'z' => 0, 'path' => ''],
            ['id' => 'coord:2080,5880,0:Brandenburg Ohio Riverfront', 'category' => 'Build 42 Landmarks', 'kind' => 'coord', 'name' => 'Brandenburg — Downtown Riverfront (B42)', 'town' => 'Brandenburg', 'folder' => '', 'x' => 2080, 'y' => 5880, 'z' => 0, 'path' => ''],
            ['id' => 'coord:720,9780,0:Ekron Community College', 'category' => 'Build 42 Landmarks', 'kind' => 'coord', 'name' => 'Ekron — Community College (B42)', 'town' => 'Ekron', 'folder' => '', 'x' => 720, 'y' => 9780, 'z' => 0, 'path' => ''],

            // Louisville & Special Sites
            ['id' => 'coord:12590,4195,0:Louisville Military Checkpoint', 'category' => 'Louisville & Special', 'kind' => 'coord', 'name' => 'Louisville — South Military Checkpoint', 'town' => 'Louisville', 'folder' => '', 'x' => 12590, 'y' => 4195, 'z' => 0, 'path' => ''],
            ['id' => 'coord:13200,2150,0:Louisville Central Park', 'category' => 'Louisville & Special', 'kind' => 'coord', 'name' => 'Louisville — Central Park & Museum', 'town' => 'Louisville', 'folder' => '', 'x' => 13200, 'y' => 2150, 'z' => 0, 'path' => ''],
            ['id' => 'coord:12030,2590,0:Louisville Three River Mansions', 'category' => 'Louisville & Special', 'kind' => 'coord', 'name' => 'Louisville — West Riverfront Mansions', 'town' => 'Louisville', 'folder' => '', 'x' => 12030, 'y' => 2590, 'z' => 0, 'path' => ''],
            ['id' => 'coord:12950,2950,0:Louisville St Peregrin Hospital', 'category' => 'Louisville & Special', 'kind' => 'coord', 'name' => 'Louisville — St. Peregrin Hospital', 'town' => 'Louisville', 'folder' => '', 'x' => 12950, 'y' => 2950, 'z' => 0, 'path' => ''],
            ['id' => 'coord:5560,12480,0:Secret Military Research Base', 'category' => 'Louisville & Special', 'kind' => 'coord', 'name' => 'Hidden Woods — Secret Military Base', 'town' => 'Secret Base', 'folder' => '', 'x' => 5560, 'y' => 12480, 'z' => 0, 'path' => ''],
        ];
    }

    public function getSandboxSchema(): array
    {
        if (self::$sandboxSchemaCache !== null) {
            return self::$sandboxSchemaCache;
        }

        $shutoffOptions = [
            1 => '1 - Instant',
            2 => '2 - 0-30 Days',
            3 => '3 - 0-2 Months',
            4 => '4 - 0-6 Months',
            5 => '5 - 0-1 Year',
            6 => '6 - 0-5 Years',
            7 => '7 - 2-6 Months',
            8 => '8 - 6-12 Months',
            9 => '9 - Disabled',
        ];

        $chanceOptions = [
            1 => '1 - Never',
            2 => '2 - Extremely Rare',
            3 => '3 - Rare',
            4 => '4 - Sometimes',
            5 => '5 - Often',
            6 => '6 - Very Often',
            7 => '7 - Always',
        ];

        $dayLengthOptions = [
            1 => '1 - 15 Minutes',
            2 => '2 - 30 Minutes',
            3 => '3 - 1 Hour',
            4 => '4 - 1 Hour, 30 Minutes',
            5 => '5 - 2 Hours',
            6 => '6 - 3 Hours',
            7 => '7 - 4 Hours',
            8 => '8 - 5 Hours',
            9 => '9 - 6 Hours',
            10 => '10 - 7 Hours',
            11 => '11 - 8 Hours',
            12 => '12 - 9 Hours',
            13 => '13 - 10 Hours',
            14 => '14 - 11 Hours',
            15 => '15 - 12 Hours',
            16 => '16 - 13 Hours',
            17 => '17 - 14 Hours',
            18 => '18 - 15 Hours',
            19 => '19 - 16 Hours',
            20 => '20 - 17 Hours',
            21 => '21 - 18 Hours',
            22 => '22 - 19 Hours',
            23 => '23 - 20 Hours',
            24 => '24 - 21 Hours',
            25 => '25 - 22 Hours',
            26 => '26 - 23 Hours',
            27 => '27 - Real-time',
        ];

        return [
            'zombies' => [
                'label' => 'Population & Zombies',
                'fields' => [
                    ['key' => 'Zombies', 'label' => 'Zombie Count', 'type' => 'select', 'options' => [1 => '1 - Insane', 2 => '2 - Very High', 3 => '3 - High', 4 => '4 - Normal', 5 => '5 - Low', 6 => '6 - None']],
                    ['key' => 'Distribution', 'label' => 'Zombie Distribution', 'type' => 'select', 'options' => [1 => '1 - Urban Focused', 2 => '2 - Uniform']],
                    ['key' => 'ZombieVoronoiNoise', 'label' => 'Voronoi Noise Distribution (B42)', 'type' => 'bool'],
                    ['key' => 'ZombieRespawn', 'label' => 'Zombie Respawn Preset', 'type' => 'select', 'options' => [1 => '1 - High', 2 => '2 - Normal', 3 => '3 - Low', 4 => '4 - None']],
                    ['key' => 'ZombieMigrate', 'label' => 'Zombie Cell Migration', 'type' => 'bool'],
                    ['key' => 'MultiHitZombies', 'label' => 'Weapon Multi-Hit', 'type' => 'bool'],
                    ['key' => 'RearVulnerability', 'label' => 'Rear Vulnerability', 'type' => 'select', 'options' => [1 => '1 - Low', 2 => '2 - Medium', 3 => '3 - High']],
                    ['key' => 'AttackBlockMovements', 'label' => 'Melee Movement Disruption', 'type' => 'bool'],
                    ['key' => 'ZombieConfig.PopulationMultiplier', 'label' => 'Population Multiplier', 'type' => 'float', 'step' => '0.05'],
                    ['key' => 'ZombieConfig.PopulationStartMultiplier', 'label' => 'Start Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'ZombieConfig.PopulationPeakMultiplier', 'label' => 'Peak Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'ZombieConfig.PopulationPeakDay', 'label' => 'Population Peak Day', 'type' => 'int'],
                    ['key' => 'ZombieConfig.RespawnHours', 'label' => 'Respawn Hours (0 = Off)', 'type' => 'float', 'step' => '1'],
                    ['key' => 'ZombieConfig.RespawnUnseenHours', 'label' => 'Respawn Unseen Hours', 'type' => 'float', 'step' => '1'],
                    ['key' => 'ZombieConfig.RespawnMultiplier', 'label' => 'Respawn Multiplier', 'type' => 'float', 'step' => '0.05'],
                    ['key' => 'ZombieConfig.RedistributeHours', 'label' => 'Redistribute Hours', 'type' => 'float', 'step' => '1'],
                    ['key' => 'ZombieConfig.FollowSoundDistance', 'label' => 'Follow Sound Distance', 'type' => 'int'],
                    ['key' => 'ZombieConfig.RallyGroupSize', 'label' => 'Rally Group Size (0 = Off)', 'type' => 'int'],
                    ['key' => 'ZombieConfig.ZombiesCountBeforeDelete', 'label' => 'Max Tracked Zombies Before Cleanup', 'type' => 'int'],
                ],
            ],
            'lore' => [
                'label' => 'Zombie Lore',
                'fields' => [
                    ['key' => 'ZombieLore.Speed', 'label' => 'Speed', 'type' => 'select', 'options' => [1 => '1 - Sprinters', 2 => '2 - Fast Shamblers', 3 => '3 - Shamblers', 4 => '4 - Random']],
                    ['key' => 'ZombieLore.SprinterPercentage', 'label' => 'Sprinter Percentage (if Random)', 'type' => 'int'],
                    ['key' => 'ZombieLore.Strength', 'label' => 'Strength', 'type' => 'select', 'options' => [1 => '1 - Superhuman', 2 => '2 - Normal', 3 => '3 - Weak', 4 => '4 - Random']],
                    ['key' => 'ZombieLore.Toughness', 'label' => 'Toughness', 'type' => 'select', 'options' => [1 => '1 - Tough', 2 => '2 - Normal', 3 => '3 - Fragile', 4 => '4 - Random']],
                    ['key' => 'ZombieLore.Transmission', 'label' => 'Transmission', 'type' => 'select', 'options' => [1 => '1 - Blood + Saliva', 2 => '2 - Saliva Only', 3 => '3 - Everyone\'s Infected', 4 => '4 - None']],
                    ['key' => 'ZombieLore.Mortality', 'label' => 'Infection Mortality', 'type' => 'select', 'options' => [1 => '1 - Instant', 2 => '2 - 0-30 Seconds', 3 => '3 - 0-1 Minutes', 4 => '4 - 0-12 Hours', 5 => '5 - 2-3 Days', 6 => '6 - 1-2 Weeks', 7 => '7 - Never']],
                    ['key' => 'ZombieLore.Reanimate', 'label' => 'Reanimate Time', 'type' => 'select', 'options' => [1 => '1 - Instant', 2 => '2 - 0-30 Seconds', 3 => '3 - 0-1 Minutes', 4 => '4 - 0-12 Hours', 5 => '5 - 2-3 Days', 6 => '6 - 1-2 Weeks']],
                    ['key' => 'ZombieLore.Cognition', 'label' => 'Cognition', 'type' => 'select', 'options' => [1 => '1 - Navigate + Use Doors', 2 => '2 - Navigate', 3 => '3 - Basic Navigation', 4 => '4 - Random']],
                    ['key' => 'ZombieLore.DoorOpeningPercentage', 'label' => 'Door Opening Percentage', 'type' => 'int'],
                    ['key' => 'ZombieLore.CrawlUnderVehicle', 'label' => 'Crawl Under Vehicles', 'type' => 'select', 'options' => [1 => '1 - Crawlers Only', 2 => '2 - Extremely Rare', 3 => '3 - Rare', 4 => '4 - Sometimes', 5 => '5 - Often', 6 => '6 - Very Often', 7 => '7 - Always']],
                    ['key' => 'ZombieLore.Memory', 'label' => 'Memory', 'type' => 'select', 'options' => [1 => '1 - Long', 2 => '2 - Normal', 3 => '3 - Short', 4 => '4 - None', 5 => '5 - Random', 6 => '6 - Random (Normal/None)']],
                    ['key' => 'ZombieLore.Sight', 'label' => 'Sight', 'type' => 'select', 'options' => [1 => '1 - Eagle', 2 => '2 - Normal', 3 => '3 - Poor', 4 => '4 - Random', 5 => '5 - Random (Normal/Poor)']],
                    ['key' => 'ZombieLore.Hearing', 'label' => 'Hearing', 'type' => 'select', 'options' => [1 => '1 - Pinpoint', 2 => '2 - Normal', 3 => '3 - Poor', 4 => '4 - Random', 5 => '5 - Random (Normal/Poor)']],
                    ['key' => 'ZombieLore.SpottedLogic', 'label' => 'B42 Stealth / Spotted Logic', 'type' => 'bool'],
                    ['key' => 'ZombieLore.ActiveOnly', 'label' => 'Day/Night Active', 'type' => 'select', 'options' => [1 => '1 - Both', 2 => '2 - Night', 3 => '3 - Day']],
                    ['key' => 'ZombieLore.ThumpNoChasing', 'label' => 'Environmental Attacks', 'type' => 'bool'],
                    ['key' => 'ZombieLore.ThumpOnConstruction', 'label' => 'Damage Construction', 'type' => 'bool'],
                    ['key' => 'ZombieLore.TriggerHouseAlarm', 'label' => 'Trigger House Alarms', 'type' => 'bool'],
                    ['key' => 'ZombieLore.ZombiesDragDown', 'label' => 'Drag Down', 'type' => 'bool'],
                    ['key' => 'ZombieLore.ZombiesCrawlersDragDown', 'label' => 'Crawlers Contribute to Drag Down', 'type' => 'bool'],
                    ['key' => 'ZombieLore.ZombiesFenceLunge', 'label' => 'Fence Lunge', 'type' => 'bool'],
                    ['key' => 'ZombieLore.FenceThumpersRequired', 'label' => 'Zombies Needed to Break Tall Fence', 'type' => 'int'],
                ],
            ],
            'world' => [
                'label' => 'Time, World & Map',
                'fields' => [
                    ['key' => 'DayLength', 'label' => 'Day Length', 'type' => 'select', 'options' => $dayLengthOptions],
                    ['key' => 'StartMonth', 'label' => 'Start Month (1-12)', 'type' => 'int'],
                    ['key' => 'StartDay', 'label' => 'Start Day (1-31)', 'type' => 'int'],
                    ['key' => 'StartTime', 'label' => 'Start Time', 'type' => 'select', 'options' => [1 => '1 - 7 AM', 2 => '2 - 9 AM', 3 => '3 - 12 PM', 4 => '4 - 2 PM', 5 => '5 - 5 PM', 6 => '6 - 9 PM', 7 => '7 - 12 AM', 8 => '8 - 2 AM', 9 => '9 - 5 AM']],
                    ['key' => 'WaterShut', 'label' => 'Water Shutoff', 'type' => 'select', 'options' => $shutoffOptions],
                    ['key' => 'ElecShut', 'label' => 'Electricity Shutoff', 'type' => 'select', 'options' => $shutoffOptions],
                    ['key' => 'WaterShutModifier', 'label' => 'Water Shutoff Modifier (Days)', 'type' => 'int'],
                    ['key' => 'ElecShutModifier', 'label' => 'Electricity Shutoff Modifier (Days)', 'type' => 'int'],
                    ['key' => 'AlarmDecayModifier', 'label' => 'Alarm Battery Decay (Days)', 'type' => 'int'],
                    ['key' => 'Helicopter', 'label' => 'Helicopter Event', 'type' => 'select', 'options' => [1 => '1 - Never', 2 => '2 - Once', 3 => '3 - Sometimes', 4 => '4 - Often']],
                    ['key' => 'MetaEvent', 'label' => 'Meta Events', 'type' => 'select', 'options' => [1 => '1 - Never', 2 => '2 - Sometimes', 3 => '3 - Often']],
                    ['key' => 'GeneratorSpawning', 'label' => 'Generator Spawn Rate', 'type' => 'select', 'options' => $chanceOptions],
                    ['key' => 'GeneratorFuelConsumption', 'label' => 'Generator Fuel Consumption', 'type' => 'float', 'step' => '0.05'],
                    ['key' => 'GeneratorTileRange', 'label' => 'Generator Tile Range (B42)', 'type' => 'int'],
                    ['key' => 'GeneratorVerticalPowerRange', 'label' => 'Generator Vertical Floors (B42)', 'type' => 'int'],
                    ['key' => 'AllowExteriorGenerator', 'label' => 'Allow Exterior Generator', 'type' => 'bool'],
                    ['key' => 'FireSpread', 'label' => 'Fire Spread', 'type' => 'bool'],
                    ['key' => 'HoursForCorpseRemoval', 'label' => 'Hours for Corpse Removal', 'type' => 'float', 'step' => '1'],
                    ['key' => 'LightBulbLifespan', 'label' => 'Light Bulb Lifespan (B42)', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'Basement.SpawnFrequency', 'label' => 'Basement Spawn Frequency (B42)', 'type' => 'select', 'options' => $chanceOptions],
                    ['key' => 'Map.AllowMiniMap', 'label' => 'Allow Mini-Map', 'type' => 'bool'],
                    ['key' => 'Map.AllowWorldMap', 'label' => 'Allow World Map', 'type' => 'bool'],
                    ['key' => 'Map.MapAllKnown', 'label' => 'Map All Known on Start', 'type' => 'bool'],
                    ['key' => 'Map.MapNeedsLight', 'label' => 'Reading Map Needs Light (B42)', 'type' => 'bool'],
                ],
            ],
            'loot' => [
                'label' => 'Loot Multipliers (B42)',
                'fields' => [
                    ['key' => 'HoursForLootRespawn', 'label' => 'Hours For Loot Respawn (0 = Off)', 'type' => 'int'],
                    ['key' => 'SeenHoursPreventLootRespawn', 'label' => 'Seen Hours Prevent Respawn', 'type' => 'int'],
                    ['key' => 'ZombiePopLootEffect', 'label' => 'Zombie Pop Loot Boost (0-20)', 'type' => 'int'],
                    ['key' => 'FoodLootNew', 'label' => 'Fresh Food Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'CannedFoodLootNew', 'label' => 'Canned Food Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'WeaponLootNew', 'label' => 'Melee Weapons Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'RangedWeaponLootNew', 'label' => 'Ranged Weapons Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'AmmoLootNew', 'label' => 'Ammunition Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'MedicalLootNew', 'label' => 'Medical Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'SurvivalGearsLootNew', 'label' => 'Survival Gear Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'MechanicsLootNew', 'label' => 'Mechanics Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'LiteratureLootNew', 'label' => 'Literature Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'SkillBookLoot', 'label' => 'Skill Books Multiplier (B42)', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'RecipeResourceLoot', 'label' => 'Recipe Magazines Multiplier (B42)', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'MediaLootNew', 'label' => 'VHS / CDs Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'MaterialLootNew', 'label' => 'Crafting Materials Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'ToolLootNew', 'label' => 'Tools Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'FarmingLootNew', 'label' => 'Farming & Seeds Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'ClothingLootNew', 'label' => 'Clothing Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'ContainerLootNew', 'label' => 'Bags & Containers Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'KeyLootNew', 'label' => 'Keys & Key Rings Multiplier (B42)', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'CookwareLootNew', 'label' => 'Cookware Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'MementoLootNew', 'label' => 'Mementos Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'OtherLootNew', 'label' => 'Other Loot Multiplier', 'type' => 'float', 'step' => '0.1'],
                ],
            ],
            'animals' => [
                'label' => 'Animals & Farming (B42)',
                'fields' => [
                    ['key' => 'AnimalStatsModifier', 'label' => 'Animal Stats Modifier', 'type' => 'select', 'options' => [1 => '1 - Ultra Fast', 2 => '2 - Very Fast', 3 => '3 - Fast', 4 => '4 - Normal', 5 => '5 - Slow', 6 => '6 - Very Slow']],
                    ['key' => 'AnimalMetaStatsModifier', 'label' => 'Animal Meta Stats Modifier', 'type' => 'select', 'options' => [1 => '1 - Ultra Fast', 2 => '2 - Very Fast', 3 => '3 - Fast', 4 => '4 - Normal', 5 => '5 - Slow', 6 => '6 - Very Slow']],
                    ['key' => 'AnimalPregnancyTime', 'label' => 'Pregnancy Duration', 'type' => 'select', 'options' => [1 => '1 - Ultra Fast', 2 => '2 - Very Fast', 3 => '3 - Fast', 4 => '4 - Normal', 5 => '5 - Slow', 6 => '6 - Very Slow']],
                    ['key' => 'AnimalAgeModifier', 'label' => 'Animal Aging Speed', 'type' => 'select', 'options' => [1 => '1 - Ultra Fast', 2 => '2 - Very Fast', 3 => '3 - Fast', 4 => '4 - Normal', 5 => '5 - Slow', 6 => '6 - Very Slow']],
                    ['key' => 'AnimalMilkIncModifier', 'label' => 'Milk Production Rate', 'type' => 'select', 'options' => [1 => '1 - Ultra Fast', 2 => '2 - Very Fast', 3 => '3 - Fast', 4 => '4 - Normal', 5 => '5 - Slow', 6 => '6 - Very Slow']],
                    ['key' => 'AnimalWoolIncModifier', 'label' => 'Wool Growth Rate', 'type' => 'select', 'options' => [1 => '1 - Ultra Fast', 2 => '2 - Very Fast', 3 => '3 - Fast', 4 => '4 - Normal', 5 => '5 - Slow', 6 => '6 - Very Slow']],
                    ['key' => 'AnimalRanchChance', 'label' => 'Animal Ranch Spawn Chance', 'type' => 'select', 'options' => $chanceOptions],
                    ['key' => 'AnimalEggHatch', 'label' => 'Egg Hatch Speed', 'type' => 'select', 'options' => [1 => '1 - Ultra Fast', 2 => '2 - Very Fast', 3 => '3 - Fast', 4 => '4 - Normal', 5 => '5 - Slow', 6 => '6 - Very Slow']],
                    ['key' => 'AnimalGrassRegrowTime', 'label' => 'Grass Regrow Hours', 'type' => 'int'],
                    ['key' => 'AnimalMetaPredator', 'label' => 'Meta Predators Attack Livestock', 'type' => 'bool'],
                    ['key' => 'AnimalMatingSeason', 'label' => 'Seasonal Mating', 'type' => 'bool'],
                    ['key' => 'AnimalSoundAttractZombies', 'label' => 'Animal Sounds Attract Zombies', 'type' => 'bool'],
                    ['key' => 'FarmingSpeedNew', 'label' => 'Crop Growth Speed Multiplier (B42)', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'FarmingAmountNew', 'label' => 'Crop Harvest Yield Multiplier (B42)', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'PlantGrowingSeasons', 'label' => 'Seasonal Crop Growing', 'type' => 'bool'],
                    ['key' => 'KillInsideCrops', 'label' => 'Indoor Crops Die', 'type' => 'bool'],
                ],
            ],
            'character' => [
                'label' => 'Character, Strain & XP',
                'fields' => [
                    ['key' => 'StarterKit', 'label' => 'Spawn With Starter Kit', 'type' => 'bool'],
                    ['key' => 'CharacterFreePoints', 'label' => 'Free Trait Points', 'type' => 'int'],
                    ['key' => 'MinutesPerPage', 'label' => 'Minutes Per Skill Book Page', 'type' => 'float', 'step' => '0.05'],
                    ['key' => 'LevelForMediaXPCutoff', 'label' => 'VHS/TV Media XP Level Cutoff', 'type' => 'int'],
                    ['key' => 'LevelForDismantleXPCutoff', 'label' => 'Dismantle XP Level Cutoff', 'type' => 'int'],
                    ['key' => 'MuscleStrainFactor', 'label' => 'Muscle Strain Factor (B42)', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'DiscomfortFactor', 'label' => 'Armor/Clothing Discomfort (B42)', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'WoundInfectionFactor', 'label' => 'Wound Infection Severity (B42)', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'SeeNotLearntRecipe', 'label' => 'Preview Unlearned Station Recipes', 'type' => 'bool'],
                    ['key' => 'EasyClimbing', 'label' => 'Easy Sheet-Rope Climbing', 'type' => 'bool'],
                    ['key' => 'BoneFracture', 'label' => 'Bone Fractures', 'type' => 'bool'],
                    ['key' => 'MultiplierConfig.Global', 'label' => 'Global XP Multiplier', 'type' => 'float', 'step' => '0.5'],
                    ['key' => 'MultiplierConfig.GlobalToggle', 'label' => 'Global Multiplier Applies to All Skills', 'type' => 'bool'],
                    ['key' => 'MultiplierConfig.Fitness', 'label' => 'Fitness XP', 'type' => 'float', 'step' => '0.5'],
                    ['key' => 'MultiplierConfig.Strength', 'label' => 'Strength XP', 'type' => 'float', 'step' => '0.5'],
                    ['key' => 'MultiplierConfig.Aiming', 'label' => 'Aiming XP', 'type' => 'float', 'step' => '0.5'],
                    ['key' => 'MultiplierConfig.Reloading', 'label' => 'Reloading XP', 'type' => 'float', 'step' => '0.5'],
                    ['key' => 'MultiplierConfig.Maintenance', 'label' => 'Maintenance XP', 'type' => 'float', 'step' => '0.5'],
                    ['key' => 'MultiplierConfig.Woodwork', 'label' => 'Carpentry XP', 'type' => 'float', 'step' => '0.5'],
                    ['key' => 'MultiplierConfig.Mechanics', 'label' => 'Mechanics XP', 'type' => 'float', 'step' => '0.5'],
                    ['key' => 'MultiplierConfig.MetalWelding', 'label' => 'Metalworking XP', 'type' => 'float', 'step' => '0.5'],
                    ['key' => 'MultiplierConfig.Blacksmith', 'label' => 'Blacksmithing XP (B42)', 'type' => 'float', 'step' => '0.5'],
                    ['key' => 'MultiplierConfig.Carving', 'label' => 'Carving XP (B42)', 'type' => 'float', 'step' => '0.5'],
                    ['key' => 'MultiplierConfig.FlintKnapping', 'label' => 'Knapping XP (B42)', 'type' => 'float', 'step' => '0.5'],
                    ['key' => 'MultiplierConfig.Masonry', 'label' => 'Masonry XP (B42)', 'type' => 'float', 'step' => '0.5'],
                    ['key' => 'MultiplierConfig.Pottery', 'label' => 'Pottery XP (B42)', 'type' => 'float', 'step' => '0.5'],
                    ['key' => 'MultiplierConfig.Glassmaking', 'label' => 'Glassmaking XP (B42)', 'type' => 'float', 'step' => '0.5'],
                    ['key' => 'MultiplierConfig.Husbandry', 'label' => 'Animal Care XP (B42)', 'type' => 'float', 'step' => '0.5'],
                    ['key' => 'MultiplierConfig.Butchering', 'label' => 'Butchering XP (B42)', 'type' => 'float', 'step' => '0.5'],
                ],
            ],
            'vehicles' => [
                'label' => 'Vehicles & Firearms',
                'fields' => [
                    ['key' => 'EnableVehicles', 'label' => 'Enable Vehicles', 'type' => 'bool'],
                    ['key' => 'CarSpawnRate', 'label' => 'Car Spawn Rate', 'type' => 'select', 'options' => [1 => '1 - None', 2 => '2 - Very Low', 3 => '3 - Low', 4 => '4 - Normal', 5 => '5 - High']],
                    ['key' => 'ChanceHasGas', 'label' => 'Chance Has Gas', 'type' => 'select', 'options' => [1 => '1 - Low', 2 => '2 - Normal', 3 => '3 - High']],
                    ['key' => 'InitialGas', 'label' => 'Initial Gas Amount', 'type' => 'select', 'options' => [1 => '1 - Very Low', 2 => '2 - Low', 3 => '3 - Normal', 4 => '4 - High', 5 => '5 - Very High', 6 => '6 - Full']],
                    ['key' => 'FuelStationGasInfinite', 'label' => 'Infinite Fuel Stations', 'type' => 'bool'],
                    ['key' => 'CarGasConsumption', 'label' => 'Gas Consumption Rate', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'LockedCar', 'label' => 'Locked Car Frequency', 'type' => 'select', 'options' => $chanceOptions],
                    ['key' => 'CarGeneralCondition', 'label' => 'General Condition', 'type' => 'select', 'options' => [1 => '1 - Very Low', 2 => '2 - Low', 3 => '3 - Normal', 4 => '4 - High', 5 => '5 - Very High']],
                    ['key' => 'CarDamageOnImpact', 'label' => 'Damage on Impact', 'type' => 'select', 'options' => [1 => '1 - Very Low', 2 => '2 - Low', 3 => '3 - Normal', 4 => '4 - High', 5 => '5 - Very High']],
                    ['key' => 'DamageToPlayerFromHitByACar', 'label' => 'Player Damage Hit by Car', 'type' => 'select', 'options' => [1 => '1 - None', 2 => '2 - Low', 3 => '3 - Normal', 4 => '4 - High', 5 => '5 - Very High']],
                    ['key' => 'TrafficJam', 'label' => 'Traffic Jams', 'type' => 'bool'],
                    ['key' => 'PlayerDamageFromCrash', 'label' => 'Player Damage From Crash', 'type' => 'bool'],
                    ['key' => 'FirearmUseDamageChance', 'label' => 'B42 Firearm Aiming Mode', 'type' => 'select', 'options' => [1 => '1 - Disabled', 2 => '2 - Zombies Only', 3 => '3 - All Targets']],
                    ['key' => 'FirearmJamMultiplier', 'label' => 'Firearm Jam Multiplier', 'type' => 'float', 'step' => '0.1'],
                    ['key' => 'FirearmNoiseMultiplier', 'label' => 'Firearm Noise Multiplier', 'type' => 'float', 'step' => '0.1'],
                ],
            ],
        ];

        return self::$sandboxSchemaCache;
    }
}
