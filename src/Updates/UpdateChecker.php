<?php

namespace ZomboidConfigManager\Updates;

use App\Models\Server;
use Throwable;
use ZomboidConfigManager\Services\SaveRepository;
use ZomboidConfigManager\Workshop\ModList;
use ZomboidConfigManager\Workshop\SteamWorkshop;

/**
 * Compares what is installed on the server with what Steam publishes. Anything it cannot find out is reported
 * as unknown ("degraded"), never as "up to date" and never as "outdated".
 */
class UpdateChecker
{
    public const MOD_SKEW_SECONDS = 300;

    public function __construct(
        private SteamManifests $manifests,
        private GameBuild $gameBuild,
        private SteamWorkshop $workshop,
        private ModList $modList,
        private SaveRepository $saves,
    ) {}

    /** Only a newer build counts: a server ahead of the branch (or unknown) is not "outdated". */
    public static function gameOutdated(?int $installed, ?int $latest): bool
    {
        return $installed !== null && $latest !== null && $latest > $installed;
    }

    /**
     * An item is outdated when Steam's copy is newer than the installed one by more than $skew seconds
     * (SteamCMD and Steam record slightly different times). Items never downloaded are "missing"; items
     * Steam gave no time for are left out.
     *
     * @return array{outdated: list<string>, missing: list<string>}
     */
    public static function outdatedItems(array $enabledIds, array $acfTimes, array $steamTimes, int $skew = self::MOD_SKEW_SECONDS): array
    {
        $outdated = [];
        $missing = [];
        foreach ($enabledIds as $id) {
            $id = (string) $id;
            if (! isset($steamTimes[$id])) {
                continue;
            }
            if (! isset($acfTimes[$id])) {
                $missing[] = $id;
            } elseif ((int) $steamTimes[$id] - (int) $acfTimes[$id] > $skew) {
                $outdated[] = $id;
            }
        }

        return ['outdated' => $outdated, 'missing' => $missing];
    }

    /**
     * @return array{game: array{outdated: bool, installed: ?int, latest: ?int}, mods: list<array{id: string, title: string, acf: int, steam: int}>, missing: list<string>, acf: ?array<string, int>, degraded: bool, note: string}
     */
    public function check(Server $server, bool $fresh = false): array
    {
        $installed = $this->manifests->installedBuild($server);
        $branch = $this->manifests->installedBranch($server);
        $latest = $this->gameBuild->latest($this->manifests->appId($server), $fresh, $branch);
        $degraded = $installed === null || $latest === null;
        $game = ['outdated' => self::gameOutdated($installed, $latest), 'installed' => $installed, 'latest' => $latest, 'branch' => $branch];

        $acf = $this->manifests->workshopTimes($server);
        $mods = [];
        $missing = [];
        try {
            $ids = $this->modList->readIni($server, $this->saves->eggSaveName($server))['workshop_ids'];
        } catch (Throwable) {
            $ids = null;
        }

        if ($ids === null || $acf === null) {
            $degraded = true;
        } elseif ($ids !== []) {
            $details = $this->workshop->details($ids, $fresh ? 0 : 240);
            $degraded = $degraded || $this->workshop->degraded();
            $steamTimes = array_filter(array_map(fn ($d) => $d['time_updated'] ?? null, $details), fn ($t) => $t !== null);
            $result = self::outdatedItems($ids, $acf, $steamTimes);
            foreach ($result['outdated'] as $id) {
                $mods[] = ['id' => $id, 'title' => (string) ($details[$id]['title'] ?? "Item {$id}"), 'acf' => (int) $acf[$id], 'steam' => (int) $steamTimes[$id]];
            }
            $missing = $result['missing'];
        }

        return ['game' => $game, 'mods' => $mods, 'missing' => $missing, 'acf' => $acf, 'degraded' => $degraded, 'note' => self::note($game, $mods, $missing, $degraded)];
    }

    private static function note(array $game, array $mods, array $missing, bool $degraded): string
    {
        $parts = [];
        if ($game['outdated']) {
            $parts[] = "Game update available (build {$game['installed']} → {$game['latest']}).";
        }
        if ($mods !== []) {
            $parts[] = count($mods) . ' mod update(s) available.';
        }
        if ($missing !== []) {
            $parts[] = count($missing) . ' mod(s) not downloaded yet.';
        }
        if ($degraded) {
            $parts[] = 'Some information could not be checked (Steam or the server did not answer).';
        }

        return $parts === [] ? 'Everything up to date.' : implode(' ', $parts);
    }
}
