<?php

namespace ZomboidConfigManager\Updates;

use App\Models\Server;
use Throwable;
use ZomboidConfigManager\Support\ServerFiles;
use ZomboidConfigManager\Workshop\SteamWorkshop;

/**
 * What SteamCMD says is installed on the server: the game build (appmanifest_<appid>.acf) and, per Workshop
 * item, when the installed copy was published (appworkshop_108600.acf). Both are Valve key-value text files.
 * Idea adapted from "Project Zomboid Mod Manager" by WildBrianNL (MIT).
 */
class SteamManifests
{
    public const DEFAULT_APP_ID = '380870';

    public function __construct(private ServerFiles $files) {}

    public static function parseBuildId(string $acf): ?int
    {
        return preg_match('/"buildid"\s+"(\d+)"/', $acf, $m) ? (int) $m[1] : null;
    }

    /** The Steam branch the server installs: UserConfig/MountedConfig BetaKey, else "public". */
    public static function parseBranch(string $acf): string
    {
        preg_match_all('/"BetaKey"\s+"([^"]*)"/i', $acf, $m);
        foreach ($m[1] as $key) {
            if ($key !== '' && preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $key)) {
                return $key;
            }
        }

        return 'public';
    }

    /**
     * workshop id => timeupdated, from the WorkshopItemsInstalled block only. Empty when the block is
     * missing or unbalanced, so a damaged file reads as "nothing known" rather than as wrong numbers.
     *
     * @return array<string, int>
     */
    public static function parseWorkshopTimes(string $acf): array
    {
        $start = strpos($acf, '"WorkshopItemsInstalled"');
        if ($start === false) {
            return [];
        }
        $open = strpos($acf, '{', $start);
        $close = $open === false ? null : self::matchBrace($acf, $open);
        if ($close === null) {
            return [];
        }
        $block = substr($acf, $open + 1, $close - $open - 1);

        $out = [];
        $pos = 0;
        while (preg_match('/"(\d{6,})"\s*\{/', $block, $m, PREG_OFFSET_CAPTURE, $pos)) {
            $itemOpen = $m[0][1] + strlen($m[0][0]) - 1;
            $itemClose = self::matchBrace($block, $itemOpen);
            if ($itemClose === null) {
                return [];
            }
            $item = substr($block, $itemOpen, $itemClose - $itemOpen);
            if (preg_match('/"timeupdated"\s+"(\d+)"/', $item, $t)) {
                $out[$m[1][0]] = (int) $t[1];
            }
            $pos = $itemClose + 1;
        }

        return $out;
    }

    /** The Steam app the egg installs (SRCDS_APPID), else the Project Zomboid dedicated server. */
    public function appId(Server $server): string
    {
        foreach ($server->variables ?? [] as $variable) {
            if (($variable->env_variable ?? '') === 'SRCDS_APPID') {
                $value = trim((string) ($variable->server_value ?? $variable->default_value ?? ''));
                if ($value !== '' && ctype_digit($value)) {
                    return $value;
                }
            }
        }

        return self::DEFAULT_APP_ID;
    }

    public function installedBuild(Server $server): ?int
    {
        $raw = $this->appManifest($server);

        return $raw === '' ? null : self::parseBuildId($raw);
    }

    public function installedBranch(Server $server): string
    {
        return self::parseBranch($this->appManifest($server));
    }

    private function appManifest(Server $server): string
    {
        try {
            return $this->files->read($server, 'steamapps/appmanifest_' . $this->appId($server) . '.acf');
        } catch (Throwable) {
            return '';
        }
    }

    /** @return ?array<string, int> null when the manifest cannot be read */
    public function workshopTimes(Server $server): ?array
    {
        try {
            $raw = $this->files->read($server, 'steamapps/workshop/appworkshop_' . SteamWorkshop::PZ_APP_ID . '.acf');
        } catch (Throwable) {
            return null;
        }
        if ($raw === '') {
            return null;
        }

        return self::parseWorkshopTimes($raw);
    }

    /** Position of the brace closing the one at $open, ignoring braces inside quoted strings. */
    private static function matchBrace(string $s, int $open): ?int
    {
        $depth = 0;
        $quoted = false;
        $len = strlen($s);
        for ($i = $open; $i < $len; $i++) {
            $c = $s[$i];
            if ($c === '"' && ($i === 0 || $s[$i - 1] !== '\\')) {
                $quoted = ! $quoted;
            } elseif (! $quoted && $c === '{') {
                $depth++;
            } elseif (! $quoted && $c === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }
}
