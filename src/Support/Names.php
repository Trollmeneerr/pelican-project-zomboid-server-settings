<?php

namespace ZomboidConfigManager\Support;

final class Names
{
    public static function save(string $name): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_\-.]/', '_', trim($name));

        return $clean !== '' ? $clean : 'Pelican';
    }

    /** A bare *.lua file name inside the server config dir: no folders, no "..", safe characters only. */
    public static function luaFile(string $filename): string
    {
        $base = basename(str_replace('\\', '/', trim($filename)));
        $base = str_replace(['/', '\\', '..'], '', $base);
        $clean = preg_replace('/[^A-Za-z0-9_\-.]/', '_', $base) ?? '';
        $clean = ltrim($clean, '.');
        if (str_ends_with(strtolower($clean), '.lua')) {
            $clean = substr($clean, 0, -4);
        }
        $clean = trim($clean, '._');

        return ($clean !== '' ? $clean : 'custom_spawnpoints') . '.lua';
    }

    public static function primarySpawnFile(string $save): string
    {
        return self::luaFile(self::save($save) . '_spawnpoints.lua');
    }
}
