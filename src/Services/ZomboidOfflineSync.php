<?php

namespace ZomboidConfigManager\Services;

use App\Models\Server;
use App\Models\User;
use Throwable;
use ZomboidConfigManager\Support\Access;
use ZomboidConfigManager\Support\IniCodec;
use ZomboidConfigManager\Support\LuaPatch;
use ZomboidConfigManager\Support\OfflineCopy;
use ZomboidConfigManager\Support\OfflineFiles;
use ZomboidConfigManager\Support\OfflineSync;
use ZomboidConfigManager\Support\ServerFiles;
use ZomboidConfigManager\Workshop\ModList;

/** How Project Zomboid's settings files are compared and sent after a server was offline. */
class ZomboidOfflineSync extends OfflineSync
{
    public const BACKUP_DIR = 'zomboid-config-backups';

    private const BACKUPS_KEPT = 40;

    public function __construct(OfflineCopy $copy, OfflineFiles $files, private ZomboidLuaSerializer $lua)
    {
        parent::__construct($copy, $files);
    }

    protected function group(string $path): array
    {
        $name = basename($path);

        return match (true) {
            $path === ModList::FILE => ['mods', 'Mod list and load order'],
            str_ends_with($name, '.ini') => ["ini:{$path}", 'Server settings of "' . substr($name, 0, -4) . '"'],
            str_ends_with($name, '_SandboxVars.lua') => ["sandbox:{$path}", 'Sandbox of "' . substr($name, 0, -16) . '"'],
            default => ['spawns', 'Spawn regions and pins'],
        };
    }

    protected function generated(string $path): bool
    {
        return ServerFiles::isGeneratedFile($path);
    }

    protected function settings(string $path, string $content): ?array
    {
        if (str_ends_with($path, '.ini')) {
            return IniCodec::parse($content);
        }

        return str_ends_with($path, '_SandboxVars.lua') ? LuaPatch::flatten($this->sandbox($content)) : null;
    }

    protected function copySettings(string $path, string $to, array $keys, string $from): string
    {
        if (str_ends_with($path, '.ini')) {
            $source = IniCodec::parse($from);
            $data = IniCodec::parse($to);
            foreach ($keys as $key) {
                if (array_key_exists($key, $source)) {
                    $data[$key] = $source[$key];
                } else {
                    unset($data[$key]);
                }
            }

            return IniCodec::serialize($data, $to, true);
        }

        $source = $this->sandbox($from);
        $data = $this->sandbox($to);
        foreach ($keys as $key) {
            $steps = explode("\0", (string) $key);
            $last = array_pop($steps);
            $have = $source;
            $slot = &$data;
            foreach ($steps as $step) {
                $have = $have[$step] ?? [];
                if (! is_array($slot[$step] ?? null)) {
                    $slot[$step] = [];
                }
                $slot = &$slot[$step];
            }
            if (is_array($have) && array_key_exists($last, $have)) {
                $slot[$last] = $have[$last];
            } else {
                unset($slot[$last]);
            }
            unset($slot);
        }

        // Keep the file's comments and layout where possible, as a normal save does.
        $out = LuaPatch::patch($to, $this->lua->parseSandboxVars($to), $data);

        return $out !== null && LuaPatch::same($this->lua->parseSandboxVars($out), $data) ? $out : $this->lua->serializeSandboxVars($data);
    }

    private function sandbox(string $raw): array
    {
        $data = $this->lua->parseSandboxVars($raw);
        if ($data === [] && trim($raw) !== '') {
            throw new \RuntimeException('The SandboxVars file could not be read.');
        }

        return SandboxTypes::normalize($data, SandboxTypes::captureCustom($data));
    }

    /** Copies go to zomboid-config-backups/ on the server itself. */
    protected function backUp(Server $server, string $path, string $content): void
    {
        $this->files->put($server, self::BACKUP_DIR . '/' . now('UTC')->format('Ymd-His') . '-' . ltrim(basename($path), '.'), $content);
        try {
            $names = array_column($this->files->list($server, self::BACKUP_DIR), 'name');
            $names = array_values(array_filter($names, fn ($n) => preg_match('/^\d{8}-\d{6}-/', $n) === 1));
            rsort($names);
            if (($old = array_slice($names, self::BACKUPS_KEPT)) !== []) {
                $this->files->drop($server, self::BACKUP_DIR, $old);
            }
        } catch (Throwable) {
            // Tidying up can wait for the next time.
        }
    }

    protected function mayWrite(Server $server, User $user): bool
    {
        return Access::allows($server, $user, ['file.create', 'file.update']);
    }
}
