<?php

namespace ZomboidConfigManager\Services;

use App\Models\Server;
use Throwable;
use ZomboidConfigManager\Support\Names;
use ZomboidConfigManager\Support\ServerFiles;

/**
 * Custom spawn regions and pins: the shared library (per server and panel-wide), syncing other saves,
 * media/maps region folders, the CustomServerSpawns mod, modded map detection and coordinate helpers.
 */
class SpawnService
{
    public const MOD_ID = 'CustomServerSpawns';

    public function __construct(
        protected ServerFiles $files,
        protected ZomboidLuaSerializer $lua,
    ) {}

    /* ------------------------------------------------------------------ pins & coordinates */

    public const MAX_COORD = 24000;

    public const MAX_FLOOR = 15;

    public static function clamp(int|string|null $value, int $max = self::MAX_COORD): int
    {
        return max(0, min($max, (int) $value));
    }

    /** World tile -> pin fields (cell + position inside the 256x256 cell). */
    public static function pinFromTile(int $x, int $y, int $z, string $name = '', string $profession = 'unemployed', bool $enabled = true): array
    {
        $x = self::clamp($x);
        $y = self::clamp($y);

        return [
            'name' => trim($name),
            'profession' => $profession !== '' ? $profession : 'unemployed',
            'worldX' => intdiv($x, 256),
            'worldY' => intdiv($y, 256),
            'posX' => $x % 256,
            'posY' => $y % 256,
            'posZ' => self::clamp($z, self::MAX_FLOOR),
            'enabled' => $enabled,
        ];
    }

    /** @return array{x: int, y: int, z: int} */
    public static function tileOf(array $pin): array
    {
        return [
            'x' => ((int) ($pin['worldX'] ?? 0)) * 256 + ((int) ($pin['posX'] ?? 0)),
            'y' => ((int) ($pin['worldY'] ?? 0)) * 256 + ((int) ($pin['posY'] ?? 0)),
            'z' => (int) ($pin['posZ'] ?? 0),
        ];
    }

    public static function pinKey(array $p): string
    {
        return implode('|', [
            (string) ($p['profession'] ?? 'unemployed'),
            (int) ($p['worldX'] ?? 0), (int) ($p['worldY'] ?? 0),
            (int) ($p['posX'] ?? 0), (int) ($p['posY'] ?? 0), (int) ($p['posZ'] ?? 0),
        ]);
    }

    /** Appends pins not already present (same profession and position). */
    public static function mergePins(array $existing, array $incoming): array
    {
        $seen = [];
        foreach ($existing as $p) {
            if (is_array($p)) {
                $seen[self::pinKey($p)] = true;
            }
        }
        foreach ($incoming as $p) {
            if (! is_array($p)) {
                continue;
            }
            $p['enabled'] = ($p['enabled'] ?? true) !== false;
            $k = self::pinKey($p);
            if (! isset($seen[$k])) {
                $seen[$k] = true;
                $existing[] = $p;
            }
        }

        return array_values($existing);
    }

    /**
     * Coordinates from a projectzomboidmap.com / b42map.com link (#XxYxZoom[xFloor], ?XxY) or plain "X, Y[, Z]".
     *
     * @return array{x: int, y: int, z: ?int}|null
     */
    public static function parseCoordinates(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (preg_match('/[#?](\d{2,5})x(\d{2,5})(?:x(\d+(?:\.\d+)?))?(?:x(-?\d{1,2}))?/i', $raw, $m)) {
            return ['x' => self::clamp($m[1]), 'y' => self::clamp($m[2]), 'z' => isset($m[4]) && $m[4] !== '' ? self::clamp($m[4], self::MAX_FLOOR) : null];
        }
        if (preg_match('/\b(\d{2,5})\s*[xX,;\s]\s*(\d{2,5})(?:\s*[xX,;\s]\s*(\d{1,2}))?\b/', $raw, $m)) {
            return ['x' => self::clamp($m[1]), 'y' => self::clamp($m[2]), 'z' => isset($m[3]) && $m[3] !== '' ? self::clamp($m[3], self::MAX_FLOOR) : null];
        }

        return null;
    }

    /** A region's file name for new custom regions: custom_<slug>_spawnpoints.lua */
    public static function fileForRegionName(string $name): string
    {
        $slug = trim(preg_replace('/[^A-Za-z0-9_-]+/', '_', strtolower($name)) ?? '', '_-');

        return Names::luaFile($slug !== '' ? "custom_{$slug}_spawnpoints.lua" : 'custom_spawnpoints.lua');
    }

    /* ------------------------------------------------------------------ shared library & cross-save sync */

    public function sharedJsonPath(Server $server): string
    {
        return ServerFiles::besideConfigDir($this->files->configDir($server), 'pz_custom_spawns.json');
    }

    /** The spawn-region library is kept per user; the old shared file is still read for root admins. */
    public static function panelLibraryPath(): string
    {
        $userId = auth()->id();

        return $userId !== null
            ? ServerFiles::panelDataDir() . '/spawn_library/user-' . (int) $userId . '.json'
            : self::legacyPanelLibraryPath();
    }

    public static function legacyPanelLibraryPath(): string
    {
        return ServerFiles::panelDataDir() . '/shared_custom_spawns.json';
    }

    /** This user's library file, or the legacy shared one for a root admin who has none yet. */
    private static function readableLibraryPath(): string
    {
        $path = self::panelLibraryPath();
        $user = auth()->user();
        if (! is_file($path) && $user !== null && method_exists($user, 'isRootAdmin') && $user->isRootAdmin()) {
            return self::legacyPanelLibraryPath();
        }

        return $path;
    }

    /**
     * After the active save's spawn files are written: keep non-primary serverfiles on disk, sync the custom
     * regions into every other save in the dir (so they show up whichever save boots), write the per-server
     * pz_custom_spawns.json and upsert the panel-wide library, then (re)build media/maps region folders.
     */
    public function saveShared(Server $server, string $saveName, array $spawnRegions, array $serverSpawnFiles, bool $writeActiveSave = true): void
    {
        $dir = $this->files->configDir($server);
        $safeName = Names::save($saveName);
        $primaryFile = "{$safeName}_spawnpoints.lua";
        $this->files->ensureDir($server, $dir);

        $normalizedFiles = [];
        foreach ($serverSpawnFiles as $rawKey => $pts) {
            if (is_array($pts)) {
                $safeKey = Names::luaFile((string) $rawKey);
                $normalizedFiles[$safeKey] = array_values(array_merge($normalizedFiles[$safeKey] ?? [], $pts));
            }
        }

        if ($writeActiveSave) {
            $this->files->write($server, "{$dir}/{$safeName}_spawnregions.lua", $this->lua->serializeSpawnRegions($spawnRegions));
            $this->files->write($server, "{$dir}/{$primaryFile}", $this->lua->serializeSpawnPoints($normalizedFiles[$primaryFile] ?? []));
        }

        $customRegions = [];
        $referencedNonPrimary = [];
        foreach ($spawnRegions as $region) {
            $name = trim((string) ($region['name'] ?? ''));
            $type = ($region['type'] ?? 'file') === 'serverfile' ? 'serverfile' : 'file';
            $path = trim((string) ($region['path'] ?? ''));
            if (($type !== 'serverfile' && in_array($name, Defaults::VANILLA_TOWNS, true)) || ($name === '' && $path === '')) {
                continue;
            }

            $isPrimary = false;
            $pins = [];
            if ($type === 'serverfile' && $path !== '') {
                $path = Names::luaFile($path);
                $isPrimary = $path === $primaryFile;
                $pins = array_values($normalizedFiles[$path] ?? []);
                if (! $isPrimary && ! isset($referencedNonPrimary[$path])) {
                    $referencedNonPrimary[$path] = true;
                    if ($writeActiveSave) {
                        $this->files->write($server, "{$dir}/{$path}", $this->lua->serializeSpawnPoints($pins));
                    }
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
            if ($file === $primaryFile || isset($referencedNonPrimary[$file]) || $pins === []) {
                continue;
            }
            $extraFiles[$file] = $pins;
            if ($writeActiveSave) {
                $this->files->write($server, "{$dir}/{$file}", $this->lua->serializeSpawnPoints($pins));
            }
        }

        // Other saves: keep their vanilla towns, replace their custom regions with ours.
        $primaryPins = array_values($normalizedFiles[$primaryFile] ?? []);
        foreach ($this->files->tryList($server, $dir) ?? [] as $entry) {
            if (! str_ends_with($entry['name'], '.ini')) {
                continue;
            }
            $otherSave = Names::save(substr($entry['name'], 0, -4));
            if ($otherSave === '' || $otherSave === $safeName) {
                continue;
            }
            try {
                $otherRegFile = "{$otherSave}_spawnregions.lua";
                $otherPrimarySp = "{$otherSave}_spawnpoints.lua";
                $otherRaw = $this->files->read($server, "{$dir}/{$otherRegFile}");
                $otherRegs = $otherRaw !== '' ? $this->lua->parseSpawnRegions($otherRaw) : Defaults::spawnRegions();

                $vanillaOnly = array_values(array_filter(
                    $otherRegs,
                    fn (array $r): bool => ($r['type'] ?? 'file') !== 'serverfile' && in_array((string) ($r['name'] ?? ''), Defaults::VANILLA_TOWNS, true)
                ));
                $synced = [];
                foreach ($customRegions as $cr) {
                    $cPath = ! empty($cr['isPrimary']) ? $otherPrimarySp : (string) ($cr['path'] ?? '');
                    if ($cPath !== '') {
                        $synced[] = [
                            'name' => (string) ($cr['name'] ?? 'Custom Server Spawns'),
                            'type' => (string) ($cr['type'] ?? 'file'),
                            'path' => $cPath,
                            'enabled' => ($cr['enabled'] ?? true) !== false,
                        ];
                    }
                }
                $this->files->write($server, "{$dir}/{$otherRegFile}", $this->lua->serializeSpawnRegions(array_merge($vanillaOnly, $synced)));
                if ($primaryPins !== []) {
                    $this->files->write($server, "{$dir}/{$otherPrimarySp}", $this->lua->serializeSpawnPoints($primaryPins));
                }
            } catch (Throwable) {
                // One unreadable save must not stop the others.
            }
        }

        $payload = ['primaryPins' => $primaryPins, 'customRegions' => $customRegions, 'extraFiles' => $extraFiles];
        $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (is_string($encoded)) {
            $sharedPath = $this->sharedJsonPath($server);
            $this->files->ensureDir($server, dirname($sharedPath));
            $this->files->write($server, $sharedPath, $encoded);
            $this->upsertPanelLibrary($customRegions, $primaryPins, $extraFiles);
        }

        $this->syncMediaMaps($server, $spawnRegions, $normalizedFiles);
    }

    private function upsertPanelLibrary(array $customRegions, array $primaryPins, array $extraFiles): void
    {
        $panelPath = self::panelLibraryPath();
        if (! is_dir(dirname($panelPath))) {
            @mkdir(dirname($panelPath), 0770, true);
        }
        $readPath = self::readableLibraryPath();
        $existing = is_file($readPath) ? json_decode((string) @file_get_contents($readPath), true) : null;

        $merged = [];
        foreach (is_array($existing['customRegions'] ?? null) ? $existing['customRegions'] : [] as $er) {
            if (is_array($er) && trim((string) ($er['name'] ?? '')) !== '') {
                $merged[strtolower(trim((string) $er['name']))] = $er;
            }
        }
        foreach ($customRegions as $cr) {
            $rName = trim((string) ($cr['name'] ?? ''));
            if ($rName !== '') {
                $merged[strtolower($rName)] = $cr;
            }
        }

        $encoded = json_encode(['primaryPins' => $primaryPins, 'customRegions' => array_values($merged), 'extraFiles' => $extraFiles], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (is_string($encoded)) {
            @file_put_contents($panelPath, $encoded, LOCK_EX);
        }
    }

    /** @return array<int, array{name: string, type: string, path: string, pins: array<int, array<string, mixed>>}> */
    public function panelLibrary(): array
    {
        $path = self::readableLibraryPath();
        $decoded = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;
        if (! is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded['customRegions'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $name = trim((string) ($entry['name'] ?? ''));
            $p = trim((string) ($entry['path'] ?? ''));
            if ($name === '' || $p === '') {
                continue;
            }
            $out[] = [
                'name' => $name,
                'type' => ($entry['type'] ?? 'serverfile') === 'serverfile' ? 'serverfile' : 'file',
                'path' => $p,
                'pins' => is_array($entry['pins'] ?? null) ? array_values($entry['pins']) : [],
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $out;
    }

    public function deleteFromPanelLibrary(string $regionName): void
    {
        $path = self::panelLibraryPath();
        $readPath = self::readableLibraryPath();
        $decoded = is_file($readPath) ? json_decode((string) @file_get_contents($readPath), true) : null;
        if (! is_array($decoded)) {
            return;
        }
        $target = strtolower(trim($regionName));
        $decoded['customRegions'] = array_values(array_filter(
            $decoded['customRegions'] ?? [],
            static fn ($r): bool => is_array($r) && strtolower(trim((string) ($r['name'] ?? ''))) !== $target
        ));
        $encoded = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (is_string($encoded)) {
            if (! is_dir(dirname($path))) {
                @mkdir(dirname($path), 0770, true);
            }
            @file_put_contents($path, $encoded, LOCK_EX);
        }
    }

    /* ------------------------------------------------------------------ media/maps & the spawns mod */

    /**
     * One group per enabled custom serverfile region that has enabled pins.
     *
     * @return array<int, array{folder: string, title: string, description: string, points: array<int, array<string, mixed>>}>
     */
    public function customGroups(array $spawnRegions, array $serverSpawnFiles): array
    {
        $groups = [];
        $used = [];
        $makeFolder = static function (string $label) use (&$used): string {
            $slug = trim(preg_replace('/[\/\\\\:*?"<>|\r\n\0]+/', '', trim($label)) ?? '', " .\t");
            $slug = $slug !== '' ? $slug : 'Custom Spawn';
            $base = $slug;
            for ($n = 2; isset($used[strtolower($slug)]); $n++) {
                $slug = "{$base} {$n}";
            }
            $used[strtolower($slug)] = true;

            return $slug;
        };

        foreach ($spawnRegions as $reg) {
            if (($reg['type'] ?? 'file') !== 'serverfile') {
                continue;
            }
            $name = trim((string) ($reg['name'] ?? ''));
            $pts = array_values(array_filter(
                $serverSpawnFiles[Names::luaFile((string) ($reg['path'] ?? ''))] ?? [],
                static fn ($p): bool => is_array($p) && ($p['enabled'] ?? true) !== false
            ));
            if ($pts === []) {
                continue;
            }
            $title = $name !== '' ? $name : 'Custom Server Spawns';
            $groups[] = ['folder' => $makeFolder($title), 'title' => $title, 'description' => "Custom spawn region: {$title}", 'points' => $pts];
        }

        return $groups;
    }

    /** media/maps/<Region>/{map.info, description.txt, spawnpoints.lua, thumb.png} for each custom group. */
    public function syncMediaMaps(Server $server, array $spawnRegions, array $serverSpawnFiles): void
    {
        foreach ($this->regionFolderFiles($this->customGroups($spawnRegions, $serverSpawnFiles), 'media/maps') as $path => $content) {
            try {
                $this->files->ensureDir($server, dirname($path));
                $this->files->write($server, $path, $content);
            } catch (Throwable) {
                // Read-only volume or node hiccup: not fatal for the save.
            }
        }
    }

    /** Copies each custom group into its own custom_<folder>_spawnpoints.lua and points the region at it. Returns the count. */
    public function copyPinsToRegions(Server $server, array &$spawnRegions, array &$serverSpawnFiles): int
    {
        $groups = $this->customGroups($spawnRegions, $serverSpawnFiles);
        if ($groups === []) {
            return 0;
        }

        $dir = $this->files->configDir($server);
        $this->files->ensureDir($server, $dir);

        $byName = [];
        foreach ($spawnRegions as $idx => $reg) {
            $n = strtolower(trim((string) ($reg['name'] ?? '')));
            if ($n !== '') {
                $byName[$n] = $idx;
            }
        }

        foreach ($groups as $group) {
            $file = Names::luaFile('custom_' . strtolower($group['folder']) . '_spawnpoints.lua');
            $serverSpawnFiles[$file] = $group['points'];
            $this->files->write($server, "{$dir}/{$file}", $this->lua->serializeSpawnPoints($group['points']));

            $key = strtolower($group['title']);
            if (isset($byName[$key])) {
                $spawnRegions[$byName[$key]] = array_merge($spawnRegions[$byName[$key]], ['type' => 'serverfile', 'path' => $file, 'enabled' => true]);
            } else {
                $spawnRegions[] = ['name' => $group['title'], 'type' => 'serverfile', 'path' => $file, 'enabled' => true];
                $byName[$key] = count($spawnRegions) - 1;
            }
        }

        return count($groups);
    }

    /** The CustomServerSpawns B42 mod: 42/mod.info plus a map folder per custom region. @return array<string, string> */
    public function modFiles(array $spawnRegions, array $serverSpawnFiles, string $modId = self::MOD_ID): array
    {
        return ["{$modId}/42/mod.info" => implode("\n", [
            'name=Custom Server Spawns',
            "id={$modId}",
            'description=Custom spawn regions with Knox Country map thumbnails for the spawn selection screen.',
            '',
        ])] + $this->regionFolderFiles($this->customGroups($spawnRegions, $serverSpawnFiles), "{$modId}/42/media/maps");
    }

    /** @return array{regions: int, folders: array<int, string>} */
    public function deployMod(Server $server, array $spawnRegions, array $serverSpawnFiles, string $modId = self::MOD_ID): array
    {
        $groups = $this->customGroups($spawnRegions, $serverSpawnFiles);
        if ($groups === []) {
            return ['regions' => 0, 'folders' => []];
        }

        foreach ($this->modFiles($spawnRegions, $serverSpawnFiles, $modId) as $relPath => $content) {
            $fullPath = "mods/{$relPath}";
            $this->files->ensureDir($server, dirname($fullPath));
            $this->files->write($server, $fullPath, $content);
        }

        return ['regions' => count($groups), 'folders' => array_column($groups, 'folder')];
    }

    /** Zip of the mod in a temp file, or null when there is nothing to package. */
    public function modZip(array $spawnRegions, array $serverSpawnFiles): ?string
    {
        $files = $this->modFiles($spawnRegions, $serverSpawnFiles);
        if (count($files) <= 1) {
            return null;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'pz_spawns_mod_') . '.zip';
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return null;
        }
        foreach ($files as $relPath => $content) {
            $zip->addFromString($relPath, $content);
        }
        $zip->close();

        return $tmp;
    }

    /** @return array<string, string> path => content */
    private function regionFolderFiles(array $groups, string $root): array
    {
        $files = [];
        foreach ($groups as $group) {
            $title = str_replace(["\r", "\n"], ' ', $group['title']);
            $desc = str_replace(["\r", "\n"], ' ', $group['description']);
            $view = self::mapView($group['points']);
            $prefix = "{$root}/{$group['folder']}";

            $files["{$prefix}/map.info"] = implode("\n", [
                "title={$title}",
                'lots=Muldraugh, KY',
                'fixed2x=true',
                "description={$desc}",
                "zoomX={$view['zoomX']}",
                "zoomY={$view['zoomY']}",
                "zoomS={$view['zoomS']}",
                '',
            ]);
            $files["{$prefix}/description.txt"] = $desc . "\n";
            $files["{$prefix}/spawnpoints.lua"] = self::globalSpawnPointsLua($group['points']);
            $files["{$prefix}/thumb.png"] = self::thumbPng($title, $view['zoomX'], $view['zoomY']);
        }

        return $files;
    }

    /** Centre and zoom for map.info, like the vanilla B42 towns (Rosewood 14.5, Muldraugh 13.5). */
    public static function mapView(array $points): array
    {
        $tiles = array_map(self::tileOf(...), array_filter($points, 'is_array'));
        if ($tiles === []) {
            return ['zoomX' => 8446, 'zoomY' => 11556, 'zoomS' => '14.5'];
        }
        $xs = array_column($tiles, 'x');
        $ys = array_column($tiles, 'y');
        $spread = max(max($xs) - min($xs), max($ys) - min($ys));

        return [
            'zoomX' => (int) round((min($xs) + max($xs)) / 2),
            'zoomY' => (int) round((min($ys) + max($ys)) / 2),
            'zoomS' => match (true) {
                $spread <= 600 => '14.5',
                $spread <= 1200 => '14.0',
                $spread <= 2200 => '13.5',
                default => '12.5',
            },
        ];
    }

    /** B42 global format: { posX = X, posY = Y, posZ = Z } per profession (like media/maps/Ekron, KY/spawnpoints.lua). */
    public static function globalSpawnPointsLua(array $points): string
    {
        $grouped = [];
        foreach ($points as $pt) {
            if (! is_array($pt) || ($pt['enabled'] ?? true) === false) {
                continue;
            }
            $prof = preg_replace('/[^A-Za-z0-9_]/', '', (string) ($pt['profession'] ?? 'unemployed')) ?: 'unemployed';
            $t = self::tileOf($pt);
            $name = trim((string) preg_replace('/[\r\n\0]+/', ' ', (string) ($pt['name'] ?? '')));
            $grouped[$prof][] = "\t\t\t{ posX = {$t['x']}, posY = {$t['y']}, posZ = {$t['z']} }," . ($name !== '' ? " -- @pin {$name}" : '');
        }
        if ($grouped === []) {
            $grouped['unemployed'] = [];
        }

        $lines = ['function SpawnPoints()', "\treturn {"];
        foreach ($grouped as $prof => $entries) {
            $lines[] = "\t\t{$prof} = {";
            array_push($lines, ...$entries);
            $lines[] = "\t\t},";
        }
        array_push($lines, "\t}", 'end', '');

        return implode("\n", $lines);
    }

    private static function thumbPng(string $title, int $x, int $y): string
    {
        if (function_exists('imagecreatetruecolor')) {
            $im = imagecreatetruecolor(256, 256);
            $bg = imagecolorallocate($im, 9, 15, 28);
            $grid = imagecolorallocate($im, 30, 41, 59);
            $accent = imagecolorallocate($im, 13, 140, 241);
            $emerald = imagecolorallocate($im, 16, 185, 129);
            $white = imagecolorallocate($im, 241, 245, 249);
            $muted = imagecolorallocate($im, 148, 163, 184);

            imagefill($im, 0, 0, $bg);
            for ($i = 32; $i < 256; $i += 32) {
                imageline($im, $i, 0, $i, 256, $grid);
                imageline($im, 0, $i, 256, $i, $grid);
            }
            imagerectangle($im, 1, 1, 254, 254, $accent);
            imagefilledellipse($im, 128, 108, 22, 22, $emerald);
            imageellipse($im, 128, 108, 34, 34, $accent);

            $short = strlen($title) > 26 ? substr($title, 0, 23) . '...' : $title;
            imagestring($im, 4, max(8, (int) ((256 - strlen($short) * 8) / 2)), 148, $short, $white);
            $coords = "{$x}, {$y}";
            imagestring($im, 3, max(8, (int) ((256 - strlen($coords) * 7) / 2)), 174, $coords, $muted);

            ob_start();
            imagepng($im);
            $png = (string) ob_get_clean();
            imagedestroy($im);
            if ($png !== '') {
                return $png;
            }
        }

        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=') ?: '';
    }

    /* ------------------------------------------------------------------ modded maps */

    /**
     * Map folders inside installed mods (workshop content 108600, .cache/mods, mods). Capped at 30 workshop
     * items and ~5.5 s so a slow node cannot hang the request.
     *
     * @return array<int, array{folder: string, title: string, workshopId: string, modName: string, hasSpawnpoints: bool, spawnPath: string}>
     */
    public function detectModdedMaps(Server $server, array $workshopIds = []): array
    {
        $detected = [];
        $started = microtime(true);
        $wsBase = 'steamapps/workshop/content/108600';

        $ids = [];
        foreach ($workshopIds as $id) {
            $id = trim((string) $id);
            if ($id !== '' && ctype_digit($id)) {
                $ids[$id] = true;
            }
        }
        foreach ($this->files->tryList($server, $wsBase) ?? [] as $entry) {
            if (! $entry['file'] && ctype_digit($entry['name'])) {
                $ids[$entry['name']] = true;
            }
        }

        foreach (array_slice(array_keys($ids), 0, 30) as $wsId) {
            if (microtime(true) - $started >= 4.5) {
                break;
            }
            $this->scanModsForMaps($server, "{$wsBase}/{$wsId}/mods", (string) $wsId, $detected);
        }
        foreach (['.cache/mods', 'mods'] as $local) {
            if (microtime(true) - $started >= 5.5) {
                break;
            }
            $this->scanModsForMaps($server, $local, 'local', $detected);
        }

        usort($detected, fn (array $a, array $b) => strcasecmp($a['title'], $b['title']));

        return array_values($detected);
    }

    private function scanModsForMaps(Server $server, string $modsRoot, string $workshopId, array &$detected): void
    {
        foreach ($this->files->tryList($server, $modsRoot) ?? [] as $mod) {
            if ($mod['file'] || str_starts_with($mod['name'], '.')) {
                continue;
            }
            foreach (["{$modsRoot}/{$mod['name']}/media/maps", "{$modsRoot}/{$mod['name']}/42/media/maps", "{$modsRoot}/{$mod['name']}/common/media/maps"] as $mapsDir) {
                foreach ($this->files->tryList($server, $mapsDir) ?? [] as $map) {
                    $folder = $map['name'];
                    if ($map['file'] || str_starts_with($folder, '.') || isset($detected[$folder])) {
                        continue;
                    }
                    $title = $folder;
                    $hasSpawnpoints = false;
                    foreach ($this->files->tryList($server, "{$mapsDir}/{$folder}") ?? [] as $f) {
                        if ($f['name'] === 'spawnpoints.lua') {
                            $hasSpawnpoints = true;
                        } elseif ($f['name'] === 'map.info') {
                            $info = $this->files->read($server, "{$mapsDir}/{$folder}/map.info");
                            if (preg_match('/^title\s*=\s*(.+)$/mi', $info, $m) && trim($m[1]) !== '') {
                                $title = trim($m[1]);
                            }
                        }
                    }
                    $detected[$folder] = [
                        'folder' => $folder,
                        'title' => $title,
                        'workshopId' => $workshopId,
                        'modName' => $mod['name'],
                        'hasSpawnpoints' => $hasSpawnpoints,
                        'spawnPath' => "media/maps/{$folder}/spawnpoints.lua",
                    ];
                }
            }
        }
    }
}
