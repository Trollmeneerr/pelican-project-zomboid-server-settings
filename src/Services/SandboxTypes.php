<?php

namespace ZomboidConfigManager\Services;

/**
 * Casts SandboxVars values to the type the game expects, using the B42 defaults, the schema and
 * types captured from the file as it was read (for mod keys the panel has no schema for).
 */
final class SandboxTypes
{
    /** @var array<string, string>|null */
    private static ?array $base = null;

    public static function normalize(array $sandbox, array $customTypes = []): array
    {
        $types = self::baseTypes();
        foreach ($customTypes as $path => $type) {
            $types[$path] ??= $type;
        }

        $cast = function (array $arr, string $prefix = '') use (&$cast, $types): array {
            $out = [];
            foreach ($arr as $k => $v) {
                $path = $prefix === '' ? (string) $k : "{$prefix}.{$k}";
                $out[$k] = is_array($v) ? $cast($v, $path) : self::castValue($v, $types[$path] ?? null);
            }

            return $out;
        };

        return $cast($sandbox);
    }

    /** Types of every scalar the panel does not know about (mod settings), so a save keeps them as they were. */
    public static function captureCustom(array $sandbox): array
    {
        $known = self::baseTypes();
        $types = [];
        $walk = function (array $arr, string $prefix = '') use (&$walk, &$types, $known): void {
            foreach ($arr as $k => $v) {
                $path = $prefix === '' ? (string) $k : "{$prefix}.{$k}";
                if (is_array($v)) {
                    $walk($v, $path);
                } elseif (! isset($known[$path])) {
                    $types[$path] = self::typeOf($v);
                }
            }
        };
        $walk($sandbox);

        return $types;
    }

    /**
     * Mod settings: each non-vanilla nested table becomes a group of its scalar fields; loose non-vanilla
     * top-level scalars go in "Other mod keys".
     *
     * @return array<string, array{label: string, fields: array<int, array{key: string, label: string, type: string}>}>
     */
    public static function modGroups(array $sandbox, array $customTypes = []): array
    {
        $vanillaTop = array_flip(array_keys(Defaults::sandbox()));
        foreach (array_keys(Defaults::sandboxFields()) as $key) {
            $vanillaTop[explode('.', $key)[0]] = true;
        }
        $vanillaTables = ['Basement', 'Map', 'ZombieLore', 'ZombieConfig', 'MultiplierConfig'];

        $groups = [];
        $other = [];
        foreach ($sandbox as $top => $val) {
            $top = (string) $top;
            if ($top === 'VERSION') {
                continue;
            }
            if (is_array($val)) {
                if (in_array($top, $vanillaTables, true)) {
                    continue;
                }
                $fields = [];
                $walk = function (array $arr, string $prefix, string $short) use (&$walk, &$fields, $customTypes): void {
                    foreach ($arr as $k => $v) {
                        $full = "{$prefix}.{$k}";
                        $s = $short === '' ? (string) $k : "{$short}.{$k}";
                        if (is_array($v)) {
                            $walk($v, $full, $s);
                        } else {
                            $fields[] = ['key' => $full, 'label' => self::humanize($s), 'type' => $customTypes[$full] ?? self::typeOf($v)];
                        }
                    }
                };
                $walk($val, $top, '');
                if ($fields !== []) {
                    $groups[$top] = ['label' => self::humanize($top), 'fields' => $fields];
                }
            } elseif (! isset($vanillaTop[$top])) {
                $other[] = ['key' => $top, 'label' => self::humanize($top), 'type' => $customTypes[$top] ?? self::typeOf($val)];
            }
        }
        if ($other !== []) {
            $groups['__other'] = ['label' => 'Other mod keys', 'fields' => $other];
        }

        return $groups;
    }

    public static function humanize(string $raw): string
    {
        return trim((string) preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', str_replace(['_', '.'], [' ', ' · '], $raw)));
    }

    public static function typeOf(mixed $v): string
    {
        return match (true) {
            is_bool($v) => 'bool',
            is_int($v) => 'int',
            is_float($v) => 'float',
            default => 'string',
        };
    }

    /** @return array<string, string> */
    private static function baseTypes(): array
    {
        if (self::$base !== null) {
            return self::$base;
        }

        $map = ['VERSION' => 'int'];
        $infer = function (array $arr, string $prefix = '') use (&$infer, &$map): void {
            foreach ($arr as $k => $v) {
                $path = $prefix === '' ? (string) $k : "{$prefix}.{$k}";
                if (is_array($v)) {
                    $infer($v, $path);
                } else {
                    $map[$path] = self::typeOf($v);
                }
            }
        };
        $infer(Defaults::sandbox());

        foreach (Defaults::sandboxFields() as $key => $field) {
            $map[$key] = match ($field['type']) {
                'bool' => 'bool',
                'float' => 'float',
                'int', 'select' => 'int',
                default => 'string',
            };
        }

        return self::$base = $map;
    }

    private static function castValue(mixed $value, ?string $type): mixed
    {
        switch ($type) {
            case 'bool':
                return is_bool($value) ? $value : in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
            case 'int':
                return (int) round((float) $value);
            case 'float':
                return (float) $value;
            case 'string':
                return (string) $value;
        }

        if (is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }
        $str = trim((string) $value);
        if ($str === 'true' || $str === 'false') {
            return $str === 'true';
        }
        if (is_numeric($str)) {
            return str_contains($str, '.') ? (float) $str : (int) $str;
        }

        return (string) $value;
    }
}
