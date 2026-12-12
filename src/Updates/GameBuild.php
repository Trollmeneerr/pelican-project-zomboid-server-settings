<?php

namespace ZomboidConfigManager\Updates;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/** The public branch build id of a Steam app, from api.steamcmd.net. Idea from WildBrianNL's mod manager (MIT). */
class GameBuild
{
    private const CACHE_SECONDS = 600;

    /** Newest build on $branch ("public", or a beta such as "unstable" that Build 42 servers use). */
    public function latest(string $appId, bool $fresh = false, string $branch = 'public'): ?int
    {
        if (! ctype_digit($appId) || ! preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $branch)) {
            return null;
        }
        $key = "zcm:game-build:{$appId}:{$branch}";
        if (! $fresh && ($cached = Cache::get($key)) !== null) {
            return (int) $cached;
        }

        try {
            $json = Http::timeout(10)->acceptJson()->get("https://api.steamcmd.net/v1/info/{$appId}")->json();
        } catch (Throwable) {
            return null;
        }
        $build = $json['data'][$appId]['depots']['branches'][$branch]['buildid'] ?? null;
        if (! is_scalar($build) || ! ctype_digit((string) $build)) {
            // Failures and garbage are not cached: the next check simply asks again.
            return null;
        }
        Cache::put($key, (int) $build, self::CACHE_SECONDS);

        return (int) $build;
    }
}
