<?php

namespace ZomboidConfigManager\Services;

use App\Models\Server;
use Illuminate\Support\Facades\Cache;
use ZomboidConfigManager\Support\ServerFiles;

/**
 * Item ids and names for the starter kit picker: vanilla ItemName.json (B41 ItemName_EN.txt fallback) and
 * each installed mod's translations, or its media/scripts when it has none. Cached 15 minutes per server.
 */
class ItemCatalog
{
    private const BUDGET = 6.5;

    public function __construct(protected ServerFiles $files) {}

    /** @return array<int, array{id: string, name: string, source: string, workshopId: string}> */
    public function items(Server $server, array $workshopIds = [], bool $refresh = false): array
    {
        $key = 'zcm:items:v2:' . $server->id;
        if ($refresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, now()->addMinutes(15), fn () => $this->discover($server, $workshopIds));
    }

    /** Select options: id => "Name (id) · source". @return array<string, string> */
    public function options(Server $server, array $workshopIds = []): array
    {
        $out = [];
        foreach ($this->items($server, $workshopIds) as $item) {
            $out[$item['id']] = "{$item['name']} ({$item['id']})" . ($item['source'] !== 'Vanilla' ? " · {$item['source']}" : '');
        }

        return $out;
    }

    private function discover(Server $server, array $workshopIds): array
    {
        $items = [];
        $started = microtime(true);

        $json = $this->files->read($server, 'media/lua/shared/Translate/EN/ItemName.json');
        if ($json !== '') {
            self::parseJson($json, 'Vanilla', '', $items);
        } else {
            $txt = $this->files->read($server, 'media/lua/shared/Translate/EN/ItemName_EN.txt');
            if ($txt !== '') {
                self::parseTxt($txt, 'Vanilla', '', $items);
            }
        }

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
        foreach (array_slice(array_keys($ids), 0, 40) as $wsId) {
            if (microtime(true) - $started >= 5.5) {
                break;
            }
            $this->scanMods($server, "{$wsBase}/{$wsId}/mods", (string) $wsId, $items, $started);
        }
        foreach (['.cache/mods', 'mods'] as $local) {
            if (microtime(true) - $started >= self::BUDGET) {
                break;
            }
            $this->scanMods($server, $local, 'local', $items, $started);
        }

        $list = array_values($items);
        usort($list, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']));

        return $list;
    }

    private function scanMods(Server $server, string $modsRoot, string $workshopId, array &$items, float $started): void
    {
        foreach ($this->files->tryList($server, $modsRoot) ?? [] as $mod) {
            if (microtime(true) - $started >= self::BUDGET) {
                return;
            }
            if ($mod['file'] || str_starts_with($mod['name'], '.')) {
                continue;
            }
            $roots = ["{$modsRoot}/{$mod['name']}", "{$modsRoot}/{$mod['name']}/42", "{$modsRoot}/{$mod['name']}/common"];

            $found = false;
            foreach ($roots as $root) {
                $translateDir = "{$root}/media/lua/shared/Translate/EN";
                $map = [];
                foreach ($this->files->tryList($server, $translateDir) ?? [] as $f) {
                    $map[strtolower($f['name'])] = $f['name'];
                }
                if (isset($map['itemname.json'])) {
                    $raw = $this->files->read($server, "{$translateDir}/{$map['itemname.json']}");
                    if ($raw !== '') {
                        self::parseJson($raw, $mod['name'], $workshopId, $items);
                        $found = true;
                    }
                }
                if (isset($map['itemname_en.txt'])) {
                    $raw = $this->files->read($server, "{$translateDir}/{$map['itemname_en.txt']}");
                    if ($raw !== '') {
                        self::parseTxt($raw, $mod['name'], $workshopId, $items);
                        $found = true;
                    }
                }
            }

            if (! $found) {
                foreach ($roots as $root) {
                    $count = 0;
                    foreach ($this->files->tryList($server, "{$root}/media/scripts") ?? [] as $sf) {
                        if ($count >= 8 || microtime(true) - $started >= self::BUDGET) {
                            break;
                        }
                        if ($sf['file'] && str_ends_with(strtolower($sf['name']), '.txt')) {
                            $raw = $this->files->read($server, "{$root}/media/scripts/{$sf['name']}");
                            if ($raw !== '') {
                                self::parseScript($raw, $mod['name'], $workshopId, $items);
                                $count++;
                            }
                        }
                    }
                }
            }
        }
    }

    public static function parseJson(string $raw, string $source, string $workshopId, array &$items): void
    {
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return;
        }
        foreach ($decoded as $id => $name) {
            if (is_string($id) && $id !== '' && ! str_starts_with($id, '$') && is_string($name)) {
                self::add($items, trim($id), trim($name), $source, $workshopId);
            }
        }
    }

    public static function parseTxt(string $raw, string $source, string $workshopId, array &$items): void
    {
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            if (preg_match('/^\s*ItemName_([A-Za-z0-9_.-]+)\s*=\s*"([^"]+)"/', $line, $m)) {
                self::add($items, trim($m[1]), trim($m[2]), $source, $workshopId);
            }
        }
    }

    public static function parseScript(string $raw, string $source, string $workshopId, array &$items): void
    {
        $module = preg_match('/^\s*module\s+([A-Za-z0-9_]+)/m', $raw, $mm) ? $mm[1] : 'Base';
        if (preg_match_all('/\bitem\s+([A-Za-z0-9_]+)\s*\{([^}]*)\}/s', $raw, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $name = preg_match('/DisplayName\s*=\s*([^,\r\n}]+)/i', $m[2], $dm) ? trim($dm[1], " \t\"'") : $m[1];
                self::add($items, "{$module}.{$m[1]}", $name, $source, $workshopId);
            }
        }
    }

    private static function add(array &$items, string $id, string $name, string $source, string $workshopId): void
    {
        if ($id !== '' && ! isset($items[$id])) {
            $items[$id] = ['id' => $id, 'name' => $name !== '' ? $name : $id, 'source' => $source, 'workshopId' => $workshopId];
        }
    }
}
