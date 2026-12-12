<?php

namespace ZomboidConfigManager\Workshop;

use App\Models\Server;
use Illuminate\Support\Facades\Cache;
use ZomboidConfigManager\Support\Names as SaveNames;
use ZomboidConfigManager\Support\ServerFiles;

/**
 * Which mods a world already has baked in, from Saves/Multiplayer/<save>/WorldDictionaryReadable.lua.
 * Taking such a mod out of Mods= corrupts the save for every player, so the page warns first.
 * Adapted from "Zomboid Workshop Mods" by Tevo (MIT).
 *
 * Presence proves, absence does not: a pure-Lua mod may register nothing. null means "unknown", and an
 * unknown result must never be shown as "safe to remove".
 */
class WorldMods
{
    public const VANILLA_MOD_ID = 'pz-vanilla';

    private const CACHE_SECONDS = 60;

    public function __construct(private ServerFiles $files, private ModList $modList) {}

    /** @return ?array<int, string> null = unknown, which is not the same as "none" */
    public function worldModIds(Server $server, string $save): ?array
    {
        if ($save === '') {
            return null;
        }
        $result = Cache::remember(
            'zcm:world-mods:' . $server->id . ':' . md5($save),
            self::CACHE_SECONDS,
            fn () => $this->fetch($server, $save)
        );

        return $result['known'] ? $result['mods'] : null;
    }

    /** Mods the world has that a "Save to server" with $data would stop loading. @return ?array<int, string> */
    public function victims(Server $server, string $save, array $data): ?array
    {
        $world = $this->worldModIds($server, $save);
        if ($world === null) {
            return null;
        }
        $planned = array_map('strtolower', ModList::plan($data)['mod_ids']);
        $victims = array_values(array_filter($world, fn (string $id) => ! in_array(strtolower($id), $planned, true)));
        sort($victims, SORT_NATURAL | SORT_FLAG_CASE);

        return $victims;
    }

    /** The mods of one entry that the world contains. @return ?array<int, string> */
    public function entryModsInWorld(Server $server, string $save, array $entry): ?array
    {
        $world = $this->worldModIds($server, $save);
        if ($world === null) {
            return null;
        }
        $ids = array_map('strtolower', ModList::entryModIds($entry));
        $hits = array_values(array_filter($world, fn (string $id) => in_array(strtolower($id), $ids, true)));
        sort($hits, SORT_NATURAL | SORT_FLAG_CASE);

        return $hits;
    }

    public function forget(Server $server, string $save): void
    {
        Cache::forget('zcm:world-mods:' . $server->id . ':' . md5($save));
    }

    /** @return array{known: bool, mods: array<int, string>} */
    private function fetch(Server $server, string $save): array
    {
        $dir = ServerFiles::besideConfigDir($this->files->configDir($server), 'Saves/Multiplayer/' . SaveNames::save($save));
        $raw = $this->files->read($server, $dir . '/WorldDictionaryReadable.lua');
        if ($raw === '' || preg_match_all('/modID = "([^"]*)"/', $raw, $m) === 0) {
            // Never booted, unreadable, or the format changed: say nothing rather than promise safety.
            return ['known' => false, 'mods' => []];
        }
        $mods = array_values(array_filter(array_unique($m[1]), fn (string $id) => $id !== '' && $id !== self::VANILLA_MOD_ID));

        return ['known' => true, 'mods' => $mods];
    }
}
