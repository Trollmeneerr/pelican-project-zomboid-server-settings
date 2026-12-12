<?php

namespace ZomboidConfigManager\Services;

use App\Models\Server;
use Throwable;
use ZomboidConfigManager\Support\IniCodec;
use ZomboidConfigManager\Support\LuaPatch;
use ZomboidConfigManager\Support\Names;
use ZomboidConfigManager\Support\ServerFiles;

/**
 * World saves in the server config dir: <save>.ini, <save>_SandboxVars.lua, <save>_spawnregions.lua,
 * <save>_spawnpoints.lua and any serverfile spawnpoint files the regions point at.
 */
class SaveRepository
{
    public function __construct(
        protected ServerFiles $files,
        protected ZomboidLuaSerializer $lua,
        protected SpawnService $spawns,
    ) {}

    public function configDir(Server $server): string
    {
        return $this->files->configDir($server);
    }

    /** The egg variable that names the save the server boots (config: server_name_variable). */
    public static function serverNameVariable(): string
    {
        return (string) (config('zomboid-config-manager.server_name_variable') ?: 'SERVER_NAME');
    }

    /** The save the egg boots (SERVER_NAME variable), or "Pelican". */
    public function eggSaveName(Server $server): string
    {
        try {
            foreach ($server->variables ?? [] as $var) {
                if (($var->env_variable ?? '') === self::serverNameVariable()) {
                    $val = trim((string) ($var->server_value ?? $var->default_value ?? ''));
                    if ($val !== '') {
                        return Names::save($val);
                    }
                }
            }
        } catch (Throwable) {
        }

        return 'Pelican';
    }

    /**
     * Saves = *.ini files in the config dir.
     *
     * @return array{saves: array<int, string>, unreachable: bool, error: string}
     */
    public function discover(Server $server): array
    {
        $dir = $this->configDir($server);
        try {
            $entries = $this->files->list($server, $dir);
        } catch (Throwable $e) {
            $msg = strtolower($e->getMessage());
            $notFound = str_contains($msg, 'not found') || str_contains($msg, 'no such file') || str_contains($msg, '404');

            return ['saves' => [], 'unreachable' => ! $notFound, 'error' => $notFound ? '' : $e->getMessage()];
        }

        $saves = [];
        foreach ($entries as $entry) {
            if ($entry['file'] && str_ends_with($entry['name'], '.ini')) {
                $saves[] = substr($entry['name'], 0, -4);
            }
        }
        sort($saves, SORT_NATURAL | SORT_FLAG_CASE);

        return ['saves' => $saves, 'unreachable' => false, 'error' => ''];
    }

    /** Which save to open when none is chosen yet: the egg's save first, then common names, then the first one. */
    public function pickDefault(array $saves, string $eggSave): ?string
    {
        foreach ([$eggSave, 'Goobers', 'Pelican', 'servertest'] as $candidate) {
            if (in_array($candidate, $saves, true)) {
                return $candidate;
            }
        }

        return $saves[0] ?? null;
    }

    /* ------------------------------------------------------------------ reading */

    public function readIniRaw(Server $server, string $save): string
    {
        return $this->files->read($server, $this->configDir($server) . '/' . Names::save($save) . '.ini');
    }

    /** @return array{raw: string, data: array<string, mixed>, customTypes: array<string, string>, fromDefaults: bool} */
    public function readSandbox(Server $server, string $save): array
    {
        $raw = $this->files->read($server, $this->configDir($server) . '/' . Names::save($save) . '_SandboxVars.lua');
        $data = $raw !== '' ? $this->lua->parseSandboxVars($raw) : [];
        $fromDefaults = $data === [];
        if ($fromDefaults) {
            $data = Defaults::sandbox();
        }
        $data = SandboxTypes::normalize($data);

        return ['raw' => $raw, 'data' => $data, 'customTypes' => SandboxTypes::captureCustom($data), 'fromDefaults' => $fromDefaults];
    }

    /**
     * Spawn regions plus every spawnpoint file they use, with the cross-save discovery and self-healing
     * the v2 loader did (other saves' custom regions, orphaned files, media/maps/Custom_* regions).
     *
     * @return array{spawnRegions: array<int, array<string, mixed>>, serverSpawnFiles: array<string, array<int, array<string, mixed>>>}
     */
    public function readSpawns(Server $server, string $save): array
    {
        $dir = $this->configDir($server);
        $safeName = Names::save($save);
        $primarySpawnFile = "{$safeName}_spawnpoints.lua";

        $existingFiles = null;
        $listing = $this->files->tryList($server, $dir);
        if ($listing !== null) {
            $existingFiles = [];
            foreach ($listing as $entry) {
                $existingFiles[strtolower($entry['name'])] = $entry['name'];
            }
        }

        // Every spawnregions/spawnpoints file in the dir gets read below: fetch them in one concurrent batch.
        $prefetched = [];
        if ($existingFiles !== null) {
            $wanted = array_values(array_filter($existingFiles, fn ($n) => str_ends_with(strtolower($n), '.lua') && (str_contains(strtolower($n), 'spawnregions') || str_contains(strtolower($n), 'spawnpoints'))));
            foreach ($this->files->readMany($server, array_map(fn ($n) => "{$dir}/{$n}", $wanted)) as $path => $content) {
                $prefetched[strtolower(basename($path))] = $content;
            }
        }

        $readIfPresent = function (string $filename) use ($server, $dir, $existingFiles, $prefetched): string {
            if ($existingFiles !== null && ! isset($existingFiles[strtolower($filename)])) {
                return '';
            }

            return $prefetched[strtolower($filename)] ?? $this->files->read($server, "{$dir}/{$filename}");
        };

        $spawnRaw = $readIfPresent("{$safeName}_spawnregions.lua");
        $spawnPointsRaw = $readIfPresent("{$safeName}_spawnpoints.lua");

        $spawnRegions = $spawnRaw !== '' ? $this->lua->parseSpawnRegions($spawnRaw) : Defaults::spawnRegions();
        $spawnPoints = $spawnPointsRaw !== '' ? $this->lua->parseSpawnPoints($spawnPointsRaw) : [];
        $serverSpawnFiles = [$primarySpawnFile => $spawnPoints];

        $existingRegMap = [];
        $registerRegionIfMissing = function (array $reg) use (&$spawnRegions, &$existingRegMap): void {
            $name = trim((string) ($reg['name'] ?? ''));
            $type = ($reg['type'] ?? 'file') === 'serverfile' ? 'serverfile' : 'file';
            $path = $type === 'serverfile' ? Names::luaFile((string) ($reg['path'] ?? '')) : trim((string) ($reg['path'] ?? ''));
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
            $p = $t === 'serverfile' ? Names::luaFile((string) ($reg['path'] ?? '')) : trim((string) ($reg['path'] ?? ''));
            $existingRegMap["{$t}|{$p}"] = true;
            $n = trim((string) ($reg['name'] ?? ''));
            if ($n !== '') {
                $existingRegMap["name|{$n}"] = true;
            }
        }

        // Custom spawnregions / spawnpoints files of other saves in the same dir.
        if ($existingFiles !== null) {
            $otherSaveSpawnPointFiles = [];
            foreach ($existingFiles as $lowerName => $actualName) {
                if (str_ends_with($lowerName, '.ini')) {
                    $otherSave = Names::save(substr($actualName, 0, -4));
                    if ($otherSave !== '' && $otherSave !== $safeName) {
                        $otherSaveSpawnPointFiles[strtolower("{$otherSave}_spawnpoints.lua")] = true;
                    }
                }
            }

            foreach ($existingFiles as $lowerName => $actualName) {
                if (! str_ends_with($lowerName, '.lua')) {
                    continue;
                }
                if (str_contains($lowerName, 'spawnregions') && $lowerName !== strtolower("{$safeName}_spawnregions.lua")) {
                    $otherRegRaw = $readIfPresent($actualName);
                    if ($otherRegRaw !== '') {
                        foreach ($this->lua->parseSpawnRegions($otherRegRaw) as $reg) {
                            $rName = trim((string) ($reg['name'] ?? ''));
                            $rType = ($reg['type'] ?? 'file') === 'serverfile' ? 'serverfile' : 'file';
                            $rPathLower = strtolower(Names::luaFile((string) ($reg['path'] ?? '')));
                            if ($rType === 'serverfile' && isset($otherSaveSpawnPointFiles[$rPathLower])) {
                                $reg['path'] = $primarySpawnFile;
                            }
                            if ($rType === 'serverfile' || ! in_array($rName, Defaults::VANILLA_TOWNS, true)) {
                                $registerRegionIfMissing($reg);
                            }
                        }
                    }

                    continue;
                }
                if (str_contains($lowerName, 'spawnpoints')) {
                    $safeSpFile = Names::luaFile($actualName);
                    $targetBucket = isset($otherSaveSpawnPointFiles[strtolower($safeSpFile)]) ? $primarySpawnFile : $safeSpFile;
                    $rawSp = $readIfPresent($actualName);
                    $parsedSp = $rawSp !== '' ? $this->lua->parseSpawnPoints($rawSp) : [];
                    if ($parsedSp !== []) {
                        $serverSpawnFiles[$targetBucket] = SpawnService::mergePins($serverSpawnFiles[$targetBucket] ?? [], $parsedSp);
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
            $safeFile = Names::luaFile($rawPath);
            if (array_key_exists($safeFile, $serverSpawnFiles)) {
                continue;
            }
            $raw = $readIfPresent($safeFile);
            $serverSpawnFiles[$safeFile] = $raw !== '' ? $this->lua->parseSpawnPoints($raw) : [];
        }

        // Self-heal orphaned media/maps/Custom_* regions back to a matching serverfile.
        foreach ($spawnRegions as $idx => $reg) {
            if (($reg['type'] ?? 'file') !== 'file') {
                continue;
            }
            $rPath = trim((string) ($reg['path'] ?? ''));
            $rName = trim((string) ($reg['name'] ?? ''));
            if (preg_match('#^media/maps/([^/]+)/spawnpoints\.lua$#i', $rPath) && ! in_array($rName, Defaults::VANILLA_TOWNS, true)) {
                $slug = strtolower(preg_replace('/[^A-Za-z0-9_-]+/', '_', $rName) ?? '');
                foreach (["custom_{$slug}_spawnpoints.lua", "{$slug}_spawnpoints.lua", $primarySpawnFile] as $cand) {
                    $safeCand = Names::luaFile($cand);
                    if (! empty($serverSpawnFiles[$safeCand])) {
                        $spawnRegions[$idx]['type'] = 'serverfile';
                        $spawnRegions[$idx]['path'] = $safeCand;
                        break;
                    }
                }
            }
        }

        // Every non-empty spawnpoint file gets a region, so the game loads it.
        foreach ($serverSpawnFiles as $spFile => $pins) {
            if (! is_array($pins) || $pins === []) {
                continue;
            }
            $safeSpFile = Names::luaFile((string) $spFile);
            if (! self::regionUsesFile($spawnRegions, $safeSpFile)) {
                $baseLabel = trim(str_replace(['_', '-'], ' ', preg_replace('/_?spawnpoints\.lua$/i', '', $safeSpFile) ?? $safeSpFile));
                $registerRegionIfMissing([
                    'name' => ($safeSpFile === $primarySpawnFile || $baseLabel === '') ? 'Custom Server Spawns' : 'Custom: ' . ucwords($baseLabel),
                    'type' => 'serverfile',
                    'path' => $safeSpFile,
                    'enabled' => true,
                ]);
            }
        }

        return ['spawnRegions' => array_values($spawnRegions), 'serverSpawnFiles' => $serverSpawnFiles];
    }

    /** Everything a save holds; used for cloning and promoting. */
    public function loadAll(Server $server, string $save): array
    {
        $sandbox = $this->readSandbox($server, $save);
        $spawns = $this->readSpawns($server, $save);
        $iniRaw = $this->readIniRaw($server, $save);

        return [
            'iniRaw' => $iniRaw,
            'iniData' => IniCodec::parse($iniRaw),
            'sandboxData' => $sandbox['data'],
            'customTypes' => $sandbox['customTypes'],
            'spawnRegions' => $spawns['spawnRegions'],
            'serverSpawnFiles' => $spawns['serverSpawnFiles'],
        ];
    }

    /* ------------------------------------------------------------------ writing */

    /**
     * Writes <save>.ini. Without $raw: three-way merge of the user's edits ($loaded -> $edited) onto the file as it is now.
     * With $raw: the text is written as given.
     *
     * @return array<string, string> the data written
     */
    public function writeIni(Server $server, string $save, array $loaded, array $edited, ?string $raw = null): array
    {
        $dir = $this->configDir($server);
        $path = $dir . '/' . Names::save($save) . '.ini';
        $this->files->ensureDir($server, $dir);

        if ($raw !== null) {
            $content = rtrim(str_replace(["\r\n", "\r"], "\n", $raw), "\n") . "\n";
            $this->files->write($server, $path, $content);

            return IniCodec::parse($content);
        }

        $diskRaw = $this->files->read($server, $path);
        $merged = IniCodec::merge(IniCodec::parse($diskRaw), $loaded, $edited);
        if ($diskRaw !== '' && $merged === IniCodec::parse($diskRaw)) {
            return $merged; // nothing changed: leave the file exactly as it is
        }
        $this->files->write($server, $path, IniCodec::serialize($merged, $diskRaw !== '' ? $diskRaw : Defaults::iniRaw(), true));

        return $merged;
    }

    /** Sets a few ini keys on whatever is on disk now (forced spawn point, map list). */
    public function setIniKeys(Server $server, string $save, array $values): void
    {
        $dir = $this->configDir($server);
        $path = $dir . '/' . Names::save($save) . '.ini';
        // A missing ini may be created; an unreadable one must not be replaced by a file with only these keys.
        $diskRaw = $this->files->readStrict($server, $path) ?? '';
        $data = array_merge(IniCodec::parse($diskRaw), array_map([IniCodec::class, 'scalar'], $values));
        if ($diskRaw !== '' && $data === IniCodec::parse($diskRaw)) {
            return;
        }
        $this->files->write($server, $path, IniCodec::serialize($data, $diskRaw));
    }

    public function writeSandbox(Server $server, string $save, array $sandbox, array $customTypes = []): array
    {
        $dir = $this->configDir($server);
        $this->files->ensureDir($server, $dir);
        $normalized = SandboxTypes::normalize($sandbox, $customTypes);
        $path = $dir . '/' . Names::save($save) . '_SandboxVars.lua';

        // Keep the file's comments and layout: rewrite only the values that changed, and nothing at all when none did.
        $current = '';
        try {
            $current = $this->files->read($server, $path);
        } catch (Throwable) {
            // New save or unreadable: write a fresh file.
        }
        $onDisk = $current !== '' ? $this->lua->parseSandboxVars($current) : [];
        if ($onDisk !== [] && LuaPatch::same($onDisk, $normalized)) {
            return $normalized;
        }
        $out = $onDisk !== [] ? LuaPatch::patch($current, $onDisk, $normalized) : null;
        if ($out === null || ! LuaPatch::same($this->lua->parseSandboxVars($out), $normalized)) {
            $out = $this->lua->serializeSandboxVars($normalized);
        }
        $this->files->write($server, $path, $out);

        return $normalized;
    }

    public function writeSandboxRaw(Server $server, string $save, string $raw): array
    {
        $parsed = $this->lua->parseSandboxVars($raw);
        if ($parsed === []) {
            throw new \InvalidArgumentException('The SandboxVars text could not be read. Check that it starts with "SandboxVars = {".');
        }

        return $this->writeSandbox($server, $save, $parsed, SandboxTypes::captureCustom($parsed));
    }

    /**
     * Writes <save>_spawnregions.lua, every spawnpoint file, then syncs the shared custom spawn library,
     * the other saves in the dir and media/maps (SpawnService::saveShared).
     *
     * @return array<int, array<string, mixed>> the regions written (orphan files get a region added)
     */
    public function writeSpawns(Server $server, string $save, array $spawnRegions, array $serverSpawnFiles): array
    {
        $dir = $this->configDir($server);
        $safeName = Names::save($save);
        $primary = "{$safeName}_spawnpoints.lua";
        $this->files->ensureDir($server, $dir);

        foreach ($serverSpawnFiles as $spFile => $pts) {
            if (! is_array($pts) || $pts === []) {
                continue;
            }
            $safeSpFile = Names::luaFile((string) $spFile);
            if (! self::regionUsesFile($spawnRegions, $safeSpFile)) {
                $baseLabel = trim(str_replace(['_', '-'], ' ', preg_replace('/^(?:custom_)?(.*?)_?spawnpoints\.lua$/i', '$1', $safeSpFile) ?? ''));
                $spawnRegions[] = [
                    'name' => ($safeSpFile === $primary || $baseLabel === '') ? 'Custom Server Spawns' : ucwords($baseLabel),
                    'type' => 'serverfile',
                    'path' => $safeSpFile,
                    'enabled' => true,
                ];
            }
        }

        $this->files->write($server, "{$dir}/{$safeName}_spawnregions.lua", $this->lua->serializeSpawnRegions($spawnRegions));

        $wrotePrimary = false;
        foreach ($serverSpawnFiles as $filename => $points) {
            if (! is_array($points)) {
                continue;
            }
            $safeFile = Names::luaFile((string) $filename);
            $this->files->write($server, "{$dir}/{$safeFile}", $this->lua->serializeSpawnPoints($points));
            $wrotePrimary = $wrotePrimary || $safeFile === $primary;
        }
        if (! $wrotePrimary) {
            $this->files->write($server, "{$dir}/{$primary}", $this->lua->serializeSpawnPoints([]));
        }

        $this->spawns->saveShared($server, $safeName, $spawnRegions, $serverSpawnFiles, false);

        return array_values($spawnRegions);
    }

    /** All four files at once (new saves, clones, promotion). */
    public function writeAll(Server $server, string $save, array $iniData, array $sandbox, array $spawnRegions, array $serverSpawnFiles, array $customTypes = [], ?string $iniBaseRaw = null): void
    {
        $dir = $this->configDir($server);
        $safeName = Names::save($save);
        $this->files->ensureDir($server, $dir);

        $diskRaw = $this->files->read($server, "{$dir}/{$safeName}.ini");
        $base = $diskRaw !== '' ? $diskRaw : ($iniBaseRaw ?? '');
        $merged = array_merge(IniCodec::parse($diskRaw), $iniData);
        $this->files->write($server, "{$dir}/{$safeName}.ini", IniCodec::serialize($merged, $base));

        $this->writeSandbox($server, $safeName, $sandbox, $customTypes);
        $this->writeSpawns($server, $safeName, $spawnRegions, $serverSpawnFiles);
    }

    /**
     * New save from a preset ("default" = vanilla B42, "goobers"), or a copy of $cloneFrom.
     * Returns the sanitised save name.
     */
    public function create(Server $server, string $name, ?string $cloneFrom = null, string $preset = 'default'): string
    {
        $dir = $this->configDir($server);
        $safeName = Names::save($name);
        $this->files->ensureDir($server, $dir);

        if ($cloneFrom !== null && $cloneFrom !== '') {
            $this->copy($server, $cloneFrom, $safeName);

            return $safeName;
        }

        if ($preset === 'goobers') {
            $goobers = Defaults::goobers($safeName);
            $regions = $this->lua->parseSpawnRegions($goobers['spawnregionsRaw']);
            $files = ["{$safeName}_spawnpoints.lua" => $this->lua->parseSpawnPoints($goobers['spawnpointsRaw'])];

            $this->files->write($server, "{$dir}/{$safeName}.ini", $goobers['iniRaw']);
            $this->files->write($server, "{$dir}/{$safeName}_SandboxVars.lua", $goobers['sandboxRaw']);
            $this->files->write($server, "{$dir}/{$safeName}_spawnregions.lua", $this->lua->serializeSpawnRegions($regions));
            foreach ($files as $f => $pts) {
                $this->files->write($server, "{$dir}/" . Names::luaFile((string) $f), $this->lua->serializeSpawnPoints($pts));
            }

            return $safeName;
        }

        $iniRaw = Defaults::iniRaw();
        $this->files->write($server, "{$dir}/{$safeName}.ini", $iniRaw);
        $this->writeAll($server, $safeName, IniCodec::parse($iniRaw), Defaults::sandbox(), Defaults::spawnRegions(), ["{$safeName}_spawnpoints.lua" => []]);

        return $safeName;
    }

    /** Copies every file of $from into $to, pointing the primary spawnpoint region at the new save's file. */
    public function copy(Server $server, string $from, string $to): void
    {
        $loaded = $this->loadAll($server, $from);
        $oldPrimary = Names::primarySpawnFile($from);
        $newPrimary = Names::primarySpawnFile($to);

        $regions = $loaded['spawnRegions'];
        foreach ($regions as $idx => $region) {
            if (($region['type'] ?? '') === 'serverfile' && Names::luaFile((string) ($region['path'] ?? '')) === $oldPrimary) {
                $regions[$idx]['path'] = $newPrimary;
            }
        }

        $files = $loaded['serverSpawnFiles'];
        if (array_key_exists($oldPrimary, $files) && $oldPrimary !== $newPrimary) {
            $files[$newPrimary] = $files[$oldPrimary];
            unset($files[$oldPrimary]);
        }

        $this->writeAll($server, $to, $loaded['iniData'], $loaded['sandboxData'], $regions, $files, $loaded['customTypes'], $loaded['iniRaw']);
    }

    /** Deletes a save's own four files (not the shared custom spawn files). */
    public function delete(Server $server, string $save): void
    {
        $safe = Names::save($save);
        $this->files->delete($server, $this->configDir($server), [
            "{$safe}.ini", "{$safe}_SandboxVars.lua", "{$safe}_spawnregions.lua", "{$safe}_spawnpoints.lua",
        ]);
    }

    public static function regionUsesFile(array $regions, string $safeFile): bool
    {
        foreach ($regions as $reg) {
            if (($reg['type'] ?? '') === 'serverfile' && Names::luaFile((string) ($reg['path'] ?? '')) === $safeFile) {
                return true;
            }
        }

        return false;
    }
}
