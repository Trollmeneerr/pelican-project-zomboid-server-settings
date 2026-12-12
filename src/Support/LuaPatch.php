<?php

namespace ZomboidConfigManager\Support;

/**
 * Edits values in an existing SandboxVars.lua in place, so the game's comments, order and indentation survive a save.
 * Returns null when the change cannot be expressed as value edits (keys added or removed, a list changed, an
 * unusual layout); the caller then writes a freshly serialised file instead.
 */
final class LuaPatch
{
    private const KEY = '(?:[A-Za-z_][A-Za-z0-9_]*|\[\s*"(?:[^"\\\\]|\\\\.)*"\s*\])';

    /** Value as the serializer writes it: the unit of comparison, so 2 and 2.0 for an int field are not a change. */
    public static function format(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => (string) $value,
            is_float($value) => (function () use ($value) {
                $f = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');

                return str_contains($f, '.') ? $f : $f . '.0';
            })(),
            is_array($value) => json_encode($value),
            default => '"' . str_replace(['\\', '"', "\n", "\r", "\t"], ['\\\\', '\\"', '\\n', '\\r', '\\t'], (string) $value) . '"',
        };
    }

    /** @return array<string, string> dot path => formatted value; lists and empty tables are leaves */
    public static function flatten(array $data, string $prefix = ''): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if ($value === null) {
                continue;
            }
            $path = $prefix === '' ? (string) $key : $prefix . "\0" . $key;
            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                $out += self::flatten($value, $path);
            } else {
                $out[$path] = self::format($value);
            }
        }

        return $out;
    }

    public static function same(array $a, array $b): bool
    {
        return self::flatten($a) === self::flatten($b);
    }

    /**
     * @param  string  $raw  the file as it is now
     * @param  array  $old  parse($raw)
     * @param  array  $new  the values to write
     */
    public static function patch(string $raw, array $old, array $new): ?string
    {
        $before = self::flatten($old);
        $after = self::flatten($new);
        $keys = array_keys($before);
        $newKeys = array_keys($after);
        sort($keys);
        sort($newKeys);
        if ($keys !== $newKeys) {
            return null;
        }
        $changed = array_filter($after, fn ($v, $k) => $before[$k] !== $v, ARRAY_FILTER_USE_BOTH);
        if ($changed === []) {
            return $raw;
        }

        $lines = preg_split('/(\r\n|\r|\n)/', $raw, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $stack = null; // null until the root "SandboxVars = {" line
        $patched = [];

        for ($i = 0; $i < count($lines); $i += 2) {
            $line = $lines[$i];
            $t = trim($line);
            if ($t === '' || str_starts_with($t, '--')) {
                continue;
            }
            if (preg_match('/^\s*(' . self::KEY . ')\s*=\s*\{\s*(?:--.*)?$/', $line, $m)) {
                if ($stack === null) {
                    $stack = [];
                } else {
                    $stack[] = self::key($m[1]);
                }

                continue;
            }
            if (preg_match('/^\s*\}\s*,?\s*(?:--.*)?$/', $line)) {
                if ($stack === null) {
                    return null;
                }
                if ($stack === []) {
                    $stack = null; // end of the root table

                    continue;
                }
                array_pop($stack);

                continue;
            }
            if ($stack === null) {
                continue; // anything outside the root table
            }
            if (! preg_match('/^(\s*(' . self::KEY . ')\s*=\s*)("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|[^,\s][^,]*?)(\s*,?\s*(?:--.*)?)$/', $line, $m)) {
                return null; // a layout this line-based patcher does not understand
            }
            $path = implode("\0", [...$stack, self::key($m[2])]);
            if (isset($changed[$path])) {
                if (str_starts_with($m[3], '{') || isset($patched[$path])) {
                    return null;
                }
                $lines[$i] = $m[1] . $changed[$path] . $m[4];
                $patched[$path] = true;
            }
        }

        return count($patched) === count($changed) ? implode('', $lines) : null;
    }

    private static function key(string $token): string
    {
        if (str_starts_with($token, '[')) {
            preg_match('/"((?:[^"\\\\]|\\\\.)*)"/', $token, $m);

            return stripcslashes($m[1] ?? '');
        }

        return $token;
    }
}
