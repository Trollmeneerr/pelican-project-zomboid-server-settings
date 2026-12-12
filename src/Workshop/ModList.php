<?php

namespace ZomboidConfigManager\Workshop;

use App\Models\Server;
use RuntimeException;
use Throwable;
use ZomboidConfigManager\Services\SaveRepository;
use ZomboidConfigManager\Support\IniCodec;
use ZomboidConfigManager\Support\ServerFiles;

/**
 * The server's Workshop mod list, kept in .zomboid-workshop.json in the server root (the same file "Zomboid
 * Workshop Mods" by Tevo used, MIT), so it survives a panel reinstall and travels with the server's backups.
 *
 * The order of "mods" is the load order. "status": "candidate" means the entry waits in the test queue and
 * never reaches this server's ini. Writes go only to the save the caller names: never "the first .ini found".
 */
class ModList
{
    public const FILE = '.zomboid-workshop.json';

    public function __construct(private ServerFiles $files, private SaveRepository $saves, private SteamWorkshop $steam) {}

    /** @return array{mods: array<int, array<string, mixed>>, extra_mod_ids: array<int, string>, homologation: array<string, mixed>, last_apply: ?array} */
    public function load(Server $server): array
    {
        // Unreadable (node down) throws: an empty list here would be saved over the real one by the next change.
        $raw = $this->files->readStrict($server, self::FILE);
        $data = $raw === null ? null : json_decode($raw, true);
        if ($raw !== null && trim($raw) !== '' && ! is_array($data)) {
            throw new RuntimeException('The mod list file (' . self::FILE . ') is damaged, so nothing was changed. Fix or delete it, then reload.');
        }

        return [
            'mods' => array_values(is_array($data['mods'] ?? null) ? $data['mods'] : []),
            'extra_mod_ids' => array_values(is_array($data['extra_mod_ids'] ?? null) ? $data['extra_mod_ids'] : []),
            'homologation' => is_array($data['homologation'] ?? null) ? $data['homologation'] : [],
            'last_apply' => is_array($data['last_apply'] ?? null) ? $data['last_apply'] : null,
        ];
    }

    public function exists(Server $server): bool
    {
        return $this->files->readStrict($server, self::FILE) !== null;
    }

    public function save(Server $server, array $data): void
    {
        $data['mods'] = array_values($data['mods'] ?? []);
        $this->files->write($server, self::FILE, (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** The mod ids one entry contributes: the ones picked by hand, else every id found. */
    public static function entryModIds(array $entry): array
    {
        $ids = $entry['selected_mod_ids'] ?? $entry['mod_ids'] ?? [];

        return array_values(array_map('strval', is_array($ids) ? $ids : []));
    }

    /**
     * What "Save to server" would write, without writing it.
     *
     * @return array{workshop_ids: array<int, string>, mod_ids: array<int, string>}
     */
    public static function plan(array $data): array
    {
        $workshopIds = [];
        $modIds = [];
        foreach ($data['mods'] ?? [] as $entry) {
            if (empty($entry['enabled']) || ($entry['status'] ?? null) === 'candidate') {
                continue;
            }
            $workshopIds[] = (string) $entry['workshop_id'];
            array_push($modIds, ...self::entryModIds($entry));
        }
        foreach ($data['extra_mod_ids'] ?? [] as $id) {
            $modIds[] = (string) $id;
        }

        return ['workshop_ids' => $workshopIds, 'mod_ids' => array_values(array_unique($modIds))];
    }

    /** @return array{workshop_ids: array<int, string>, mod_ids: array<int, string>} */
    public function readIni(Server $server, string $save): array
    {
        return self::parseIniLists($this->rawIni($server, $save));
    }

    /** @return array{workshop_ids: array<int, string>, mod_ids: array<int, string>} */
    public static function parseIniLists(string $raw): array
    {
        $ini = IniCodec::parse($raw);
        $split = fn (string $key): array => array_values(array_filter(array_map('trim', explode(';', (string) ($ini[$key] ?? ''))), fn ($v) => $v !== ''));
        // Build 42 writes mod ids as "\ModId"; everything here works with the bare id.
        $mods = array_values(array_unique(array_filter(array_map(fn ($id) => ltrim($id, '\\'), $split('Mods')), fn ($v) => $v !== '')));

        return ['workshop_ids' => $split('WorkshopItems'), 'mod_ids' => $mods];
    }

    /** True when the ini writes mod ids in the Build 42 form ("\ModId"), so writes keep that form. */
    public static function usesBackslashIds(string $raw): bool
    {
        $mods = (string) (IniCodec::parse($raw)['Mods'] ?? '');

        return str_starts_with(ltrim($mods), '\\') || str_contains($mods, ';\\');
    }

    /**
     * Writes Mods= and WorkshopItems= of one save from the list, and keeps what was there for undo.
     *
     * @return array{workshop_ids: array<int, string>, mod_ids: array<int, string>}
     */
    public function applyToIni(Server $server, string $save, array $data): array
    {
        $raw = $this->rawIni($server, $save);
        $before = self::parseIniLists($raw);
        $plan = self::plan($data);
        $this->writeLists($server, $save, $plan, self::usesBackslashIds($raw));

        $data['last_apply'] = ['boot' => $this->bootMarker($server), 'save' => $save, 'ini' => $before];
        $this->save($server, $data);

        return $plan;
    }

    /**
     * Writes only Mods=/WorkshopItems= of a save, without touching that server's own mod list file.
     * Used for the test server, which may manage its own mods.
     */
    public function writeIniLists(Server $server, string $save, array $lists): void
    {
        $raw = $this->rawIni($server, $save);
        $this->writeLists($server, $save, $lists, self::usesBackslashIds($raw));
    }

    /** Downloaded files may go only when the save no longer loads the item; unknown counts as "still loads". */
    public function safeToDeleteFiles(Server $server, string $save, string $workshopId): bool
    {
        try {
            return ! in_array($workshopId, $this->readIni($server, $save)['workshop_ids'], true);
        } catch (Throwable) {
            return false;
        }
    }

    /** The undo window is open while the last save has not been booted yet: after a boot the world has changed. */
    public function canUndoApply(Server $server, array $data): bool
    {
        $last = $data['last_apply'] ?? null;

        return is_array($last) && isset($last['ini']) && ($last['boot'] ?? null) === $this->bootMarker($server);
    }

    /** Puts Mods=/WorkshopItems= back as they were before the last save. The list itself stays as it is. */
    public function undoApply(Server $server, string $save, array $data): array
    {
        if (! $this->canUndoApply($server, $data)) {
            throw new RuntimeException('There is no save to undo, or the server has restarted since.');
        }
        $target = (string) ($data['last_apply']['save'] ?? $save);
        $raw = $this->rawIni($server, $target);
        $lists = [
            'workshop_ids' => array_map('strval', $data['last_apply']['ini']['workshop_ids'] ?? []),
            'mod_ids' => array_map('strval', $data['last_apply']['ini']['mod_ids'] ?? []),
        ];
        $this->writeLists($server, $target, $lists, self::usesBackslashIds($raw));

        $data['last_apply'] = null;
        $this->save($server, $data);

        return $lists;
    }

    /**
     * Brings the list in line with what an ini actually runs (the pure part of "Import current setup").
     *
     * @param  array{workshop_ids: array<int, string>, mod_ids: array<int, string>}  $ini
     * @param  array<string, array<string, mixed>>  $details  Steam details per workshop id
     * @param  array<string, array<int, string>>  $diskIds  mod ids found on disk per workshop id
     * @return array{data: array, imported: int, extras: array<int, string>, disabled: int}
     */
    public static function mergeFromIni(array $data, array $ini, array $details, array $diskIds): array
    {
        $iniIds = array_map('strtolower', $ini['mod_ids']);
        $existing = [];
        foreach ($data['mods'] ?? [] as $entry) {
            $existing[(string) $entry['workshop_id']] = $entry;
        }

        $claimed = [];
        $mods = [];
        foreach ($ini['workshop_ids'] as $workshopId) {
            $workshopId = (string) $workshopId;
            $entry = $existing[$workshopId] ?? null;
            unset($existing[$workshopId]);
            if ($entry === null) {
                $item = $details[$workshopId] ?? [];
                $entry = [
                    'workshop_id' => $workshopId,
                    'title' => (string) ($item['title'] ?? "Item {$workshopId}"),
                    'preview_url' => $item['preview_url'] ?? null,
                    'mod_ids' => array_values(array_unique(array_merge(
                        $diskIds[$workshopId] ?? [],
                        SteamWorkshop::extractModIds((string) ($item['description'] ?? ''))
                    ))),
                ];
            }
            $selected = array_values(array_filter($entry['mod_ids'] ?? [], fn ($id) => in_array(strtolower((string) $id), $iniIds, true)));
            foreach ($selected as $id) {
                $claimed[strtolower((string) $id)] = true;
            }
            $entry['selected_mod_ids'] = $selected;
            $entry['enabled'] = true;
            unset($entry['status']);
            $mods[] = $entry;
        }

        $disabled = 0;
        foreach ($existing as $entry) {
            if (! empty($entry['enabled']) && ($entry['status'] ?? null) !== 'candidate') {
                $entry['enabled'] = false;
                $disabled++;
            }
            $mods[] = $entry;
        }

        $extras = array_values(array_unique(array_filter($ini['mod_ids'], fn ($id) => ! isset($claimed[strtolower((string) $id)]))));
        $data['mods'] = $mods;
        $data['extra_mod_ids'] = $extras;

        return ['data' => $data, 'imported' => count($ini['workshop_ids']), 'extras' => $extras, 'disabled' => $disabled];
    }

    /**
     * "Import current setup": the list merged with what $save's ini runs. Writes nothing; the caller saves.
     * Throws when the ini cannot be read.
     *
     * @return array{data: array, imported: int, extras: array<int, string>, disabled: int}
     */
    public function importCurrent(Server $server, string $save, array $data): array
    {
        $ini = $this->readIni($server, $save);
        $known = array_map(fn ($e) => (string) $e['workshop_id'], $data['mods'] ?? []);
        $new = array_values(array_diff($ini['workshop_ids'], $known));
        $details = $new === [] ? [] : $this->steam->details($new);
        $disk = [];
        foreach ($new as $id) {
            $disk[$id] = $this->scanModIdsOnDisk($server, $id);
        }

        return self::mergeFromIni($data, $ini, $details, $disk);
    }

    /**
     * Mod ids from the mod.info files of a downloaded item (Build 42 layout with version folders included).
     *
     * @return array<int, string>
     */
    public function scanModIdsOnDisk(Server $server, string $workshopId): array
    {
        if (! ctype_digit($workshopId)) {
            return [];
        }
        $base = 'steamapps/workshop/content/' . SteamWorkshop::PZ_APP_ID . "/{$workshopId}/mods";
        $modDirs = $this->files->tryList($server, $base) ?? [];

        $ids = [];
        foreach ($modDirs as $modDir) {
            if ($modDir['file']) {
                continue;
            }
            $candidates = ["{$base}/{$modDir['name']}/mod.info"];
            foreach ($this->files->tryList($server, "{$base}/{$modDir['name']}") ?? [] as $sub) {
                if (! $sub['file'] && preg_match('/^(42|common)/i', $sub['name'])) {
                    $candidates[] = "{$base}/{$modDir['name']}/{$sub['name']}/mod.info";
                }
            }
            foreach ($candidates as $path) {
                if (preg_match('/^\s*id\s*=\s*(.+?)\s*$/mi', $this->files->read($server, $path), $m)) {
                    $ids[] = trim($m[1]);
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /** Name of the newest server DebugLog: Project Zomboid names it after the boot time, so it marks a boot. */
    public function bootMarker(Server $server): ?string
    {
        $dir = ServerFiles::besideConfigDir($this->files->configDir($server), 'Logs');
        return \ZomboidConfigManager\Support\ServerLogs::newest(array_column($this->files->tryList($server, $dir) ?? [], 'name'));
    }

    private function rawIni(Server $server, string $save): string
    {
        try {
            $raw = $this->saves->readIniRaw($server, $save);
        } catch (Throwable) {
            $raw = '';
        }
        if (trim($raw) === '') {
            throw new RuntimeException("The server config for \"{$save}\" could not be read, so nothing was written.");
        }

        return $raw;
    }

    private function writeLists(Server $server, string $save, array $lists, bool $backslash = false): void
    {
        $mods = array_map(fn ($id) => ($backslash ? '\\' : '') . ltrim((string) $id, '\\'), $lists['mod_ids']);
        $this->saves->setIniKeys($server, $save, [
            'WorkshopItems' => implode(';', $lists['workshop_ids']),
            'Mods' => implode(';', $mods),
        ]);
    }
}
