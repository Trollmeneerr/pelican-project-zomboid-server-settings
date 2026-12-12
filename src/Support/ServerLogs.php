<?php

namespace ZomboidConfigManager\Support;

/** Project Zomboid log files are named dd-MM-yy_HH-mm-ss_<kind>.txt, so "newest" needs the date, not the name. */
final class ServerLogs
{
    /** The newest *DebugLog-server.txt among $names, or null. */
    public static function newest(array $names): ?string
    {
        $best = null;
        $bestKey = null;
        foreach ($names as $name) {
            if (! is_string($name) || ! str_ends_with($name, 'DebugLog-server.txt')) {
                continue;
            }
            $key = preg_match('/^(\d{2})-(\d{2})-(\d{2})_(\d{2})-(\d{2})-(\d{2})_/', $name, $m)
                ? "1{$m[3]}{$m[2]}{$m[1]}{$m[4]}{$m[5]}{$m[6]}"
                : '0' . $name;
            if ($bestKey === null || strcmp($key, $bestKey) > 0) {
                $best = $name;
                $bestKey = $key;
            }
        }

        return $best;
    }
}
