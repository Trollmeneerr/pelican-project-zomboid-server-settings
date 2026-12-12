<?php

namespace ZomboidConfigManager\Services;

use App\Models\Server;
use Illuminate\Support\Facades\Cache;
use Throwable;
use ZomboidConfigManager\Support\Access;
use ZomboidConfigManager\Support\IniCodec;
use ZomboidConfigManager\Support\Names;
use ZomboidConfigManager\Support\ServerFiles;

/**
 * Sandbox presets (per server, "Sandbox Presets/" next to the config dir), ini presets (panel-wide)
 * and copying an ini from another Zomboid server the user can access.
 */
class PresetStore
{
    public const BUILTIN_SANDBOX = [
        'default' => 'Build 42 defaults',
        'goobers' => 'Goobers (custom B42)',
        'apocalypse' => 'Apocalypse',
        'survivor' => 'Survivor',
        'builder' => 'Builder (low zombies, high loot)',
        'sprinters' => 'Sprinters',
    ];

    public function __construct(
        protected ServerFiles $files,
        protected ZomboidLuaSerializer $lua,
    ) {}

    /* ------------------------------------------------------------------ sandbox */

    public function applySandboxPreset(array $current, string $preset): array
    {
        if ($preset === 'default') {
            return Defaults::sandbox();
        }
        if ($preset === 'goobers') {
            return SandboxTypes::normalize($this->lua->parseSandboxVars(Defaults::goobers()['sandboxRaw']));
        }

        $vars = array_replace_recursive(Defaults::sandbox(), $current);

        return match ($preset) {
            'apocalypse' => array_replace_recursive($vars, [
                'Zombies' => 4, 'MultiHitZombies' => false,
                'ZombieLore' => ['Speed' => 2, 'Strength' => 2, 'Toughness' => 2, 'Transmission' => 1, 'ZombiesDragDown' => true],
                'ZombieConfig' => ['PopulationMultiplier' => 0.65, 'PopulationStartMultiplier' => 1.0, 'PopulationPeakMultiplier' => 1.5],
                'FoodLootNew' => 0.8, 'WeaponLootNew' => 0.6, 'RangedWeaponLootNew' => 0.6, 'AmmoLootNew' => 0.6,
            ]),
            'survivor' => array_replace_recursive($vars, [
                'Zombies' => 4, 'MultiHitZombies' => true,
                'ZombieLore' => ['Speed' => 2, 'Strength' => 2, 'Toughness' => 3, 'Transmission' => 1, 'ZombiesDragDown' => false],
                'ZombieConfig' => ['PopulationMultiplier' => 0.55, 'PopulationStartMultiplier' => 0.8, 'PopulationPeakMultiplier' => 1.2],
                'FoodLootNew' => 1.0, 'WeaponLootNew' => 1.0, 'RangedWeaponLootNew' => 1.0, 'AmmoLootNew' => 1.0,
            ]),
            'builder' => array_replace_recursive($vars, [
                'Zombies' => 5, 'MultiHitZombies' => true,
                'ZombieLore' => ['Speed' => 3, 'Strength' => 3, 'Toughness' => 3, 'Transmission' => 2, 'ZombiesDragDown' => false],
                'ZombieConfig' => ['PopulationMultiplier' => 0.25, 'PopulationStartMultiplier' => 0.35, 'PopulationPeakMultiplier' => 0.6],
                'FoodLootNew' => 2.0, 'WeaponLootNew' => 2.0, 'MaterialLootNew' => 2.0, 'ToolLootNew' => 2.0,
            ]),
            'sprinters' => array_replace_recursive($vars, [
                'Zombies' => 3, 'MultiHitZombies' => false,
                'ZombieLore' => ['Speed' => 1, 'Strength' => 1, 'Toughness' => 1, 'Transmission' => 1, 'Cognition' => 1, 'ZombiesDragDown' => true],
                'ZombieConfig' => ['PopulationMultiplier' => 1.2, 'PopulationStartMultiplier' => 1.0, 'PopulationPeakMultiplier' => 2.0],
                'FoodLootNew' => 0.4, 'WeaponLootNew' => 0.4, 'AmmoLootNew' => 0.4,
            ]),
            default => $vars,
        };
    }

    private function sandboxDir(Server $server): string
    {
        return ServerFiles::besideConfigDir($this->files->configDir($server), 'Sandbox Presets');
    }

    /** @return array<int, string> */
    public function listSandbox(Server $server): array
    {
        $presets = [];
        foreach ($this->files->tryList($server, $this->sandboxDir($server)) ?? [] as $entry) {
            if ($entry['file'] && str_ends_with($entry['name'], '.lua')) {
                $presets[] = substr($entry['name'], 0, -4);
            }
        }
        sort($presets, SORT_NATURAL | SORT_FLAG_CASE);

        return $presets;
    }

    public function saveSandbox(Server $server, string $name, array $sandbox, array $customTypes = []): string
    {
        $dir = $this->sandboxDir($server);
        $safe = Names::save($name);
        $this->files->ensureDir($server, $dir);
        $this->files->write($server, "{$dir}/{$safe}.lua", $this->lua->serializeSandboxVars(SandboxTypes::normalize($sandbox, $customTypes)));

        return $safe;
    }

    public function loadSandbox(Server $server, string $name): array
    {
        $raw = $this->files->read($server, $this->sandboxDir($server) . '/' . Names::save($name) . '.lua');
        $parsed = $raw !== '' ? $this->lua->parseSandboxVars($raw) : [];

        return $parsed !== [] ? SandboxTypes::normalize($parsed) : [];
    }

    public function deleteSandbox(Server $server, string $name): void
    {
        $this->files->delete($server, $this->sandboxDir($server), [Names::save($name) . '.lua']);
    }

    /* ------------------------------------------------------------------ ini (panel-wide) */

    /**
     * Presets hold join/RCON passwords and tokens, so each user gets their own folder. Presets saved by
     * older versions (one shared folder) are only shown to root admins.
     */
    private function iniDir(): string
    {
        $userId = auth()->id();

        return $this->legacyIniDir() . ($userId !== null ? '/user-' . (int) $userId : '');
    }

    private function legacyIniDir(): string
    {
        return ServerFiles::panelDataDir() . '/ini_presets';
    }

    /** @return array<int, string> the folders this user may use: their own first, then the legacy one for root admins */
    private function iniDirs(): array
    {
        $dirs = [$this->iniDir()];
        $user = auth()->user();
        if ($user !== null && method_exists($user, 'isRootAdmin') && $user->isRootAdmin()) {
            $dirs[] = $this->legacyIniDir();
        }

        return array_values(array_unique($dirs));
    }

    /** @return array<int, string> */
    public function listIni(): array
    {
        $presets = [];
        foreach ($this->iniDirs() as $dir) {
            foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $file) {
                if (is_file("{$dir}/{$file}") && str_ends_with($file, '.ini')) {
                    $presets[substr($file, 0, -4)] = true;
                }
            }
        }
        $presets = array_keys($presets);
        sort($presets, SORT_NATURAL | SORT_FLAG_CASE);

        return array_map('strval', $presets);
    }

    public function saveIni(string $name, array $iniData, string $baseRaw = ''): string
    {
        $dir = $this->iniDir();
        if (! is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $safe = Names::save($name);
        file_put_contents("{$dir}/{$safe}.ini", IniCodec::serialize($iniData, $baseRaw !== '' ? $baseRaw : Defaults::iniRaw()), LOCK_EX);

        return $safe;
    }

    public function loadIniRaw(string $name): string
    {
        foreach ($this->iniDirs() as $dir) {
            $path = $dir . '/' . Names::save($name) . '.ini';
            if (is_file($path)) {
                return (string) file_get_contents($path);
            }
        }

        return '';
    }

    public function deleteIni(string $name): void
    {
        foreach ($this->iniDirs() as $dir) {
            $path = $dir . '/' . Names::save($name) . '.ini';
            if (is_file($path)) {
                @unlink($path);

                return;
            }
        }
    }

    /* ------------------------------------------------------------------ other servers */

    /**
     * Saves on the other Zomboid servers this user may read files on (owner, admin, or subuser with file.read-content).
     *
     * @return array<string, string> "serverId:save" => "Server / save.ini"
     */
    public function otherServerInis(Server $current, $user, bool $refresh = false): array
    {
        if (! $user) {
            return [];
        }

        $key = 'zcm:other-inis:' . $user->id . ':' . $current->id;
        if ($refresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, now()->addMinutes(3), function () use ($current, $user): array {
            $out = [];
            try {
                $servers = Server::with(['egg', 'variables'])->get();
            } catch (Throwable) {
                return [];
            }

            foreach ($servers as $srv) {
                if ((int) $srv->id === (int) $current->id || ! Access::isZomboidServer($srv) || ! Access::allows($srv, $user, ['file.read-content'])) {
                    continue;
                }
                try {
                    $dir = $this->files->configDir($srv);
                    foreach ($this->files->list($srv, $dir) as $entry) {
                        if ($entry['file'] && str_ends_with($entry['name'], '.ini')) {
                            $save = substr($entry['name'], 0, -4);
                            $out["{$srv->id}:{$save}"] = "{$srv->name} / {$save}.ini";
                        }
                    }
                } catch (Throwable) {
                    // Node offline: skip that server.
                }
            }

            return $out;
        });
    }

    /** Reads another server's ini after checking the user may read it. */
    public function otherServerIniRaw(string $ref, $user): string
    {
        [$id, $save] = array_pad(explode(':', $ref, 2), 2, '');
        $srv = Server::find((int) $id);
        if (! $srv instanceof Server || $save === '' || ! Access::isZomboidServer($srv) || ! Access::allows($srv, $user, ['file.read-content'])) {
            return '';
        }

        return $this->files->read($srv, $this->files->configDir($srv) . '/' . Names::save($save) . '.ini');
    }
}
