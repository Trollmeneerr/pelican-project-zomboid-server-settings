<?php

namespace ZomboidConfigManager\Services;

/** Built-in data (Build 42 defaults, the Goobers preset, sandbox schema, location presets), loaded from resources/data once per process. */
final class Defaults
{
    /** @var array<string, mixed> */
    private static array $cache = [];

    public const VANILLA_TOWNS = [
        'Muldraugh, KY',
        'West Point, KY',
        'Rosewood, KY',
        'Riverside, KY',
        'Echo Creek, KY',
        'Irvington, KY',
        'Brandenburg, KY',
        'Ekron, KY',
    ];

    public const DEFAULT_STARTER_KIT = 'Base.Crisps,Base.WaterBottleFull,Base.Bag_Schoolbag,Base.BaseballBat,Base.Hammer';

    public const PROFESSIONS = [
        'unemployed' => 'Unemployed', 'fireofficer' => 'Fire officer', 'policeofficer' => 'Police officer', 'parkranger' => 'Park ranger',
        'constructionworker' => 'Construction worker', 'securityguard' => 'Security guard', 'carpenter' => 'Carpenter', 'burglar' => 'Burglar',
        'chef' => 'Chef', 'repairman' => 'Repairman', 'farmer' => 'Farmer', 'fisherman' => 'Fisherman', 'doctor' => 'Doctor',
        'veteran' => 'Veteran', 'nurse' => 'Nurse', 'lumberjack' => 'Lumberjack', 'fitnessinstructor' => 'Fitness instructor',
        'burgerflipper' => 'Burger flipper', 'electrician' => 'Electrician', 'engineer' => 'Engineer', 'metalworker' => 'Metalworker',
        'mechanics' => 'Mechanic', 'tailor' => 'Tailor',
    ];

    private static function load(string $name): mixed
    {
        return self::$cache[$name] ??= require dirname(__DIR__, 2) . "/resources/data/{$name}.php";
    }

    public static function iniRaw(): string
    {
        return self::load('default-ini');
    }

    /** @return array<string, mixed> */
    public static function sandbox(): array
    {
        return self::load('default-sandbox');
    }

    /** @return array<int, array{name: string, type: string, path: string}> */
    public static function spawnRegions(): array
    {
        return self::load('default-spawnregions');
    }

    /** @return array{iniRaw: string, sandboxRaw: string, spawnregionsRaw: string, spawnpointsRaw: string} */
    public static function goobers(string $saveName = 'Goobers'): array
    {
        $preset = self::load('goobers');
        $preset['spawnregionsRaw'] = str_replace('servertest_spawnpoints.lua', "{$saveName}_spawnpoints.lua", $preset['spawnregionsRaw']);

        return $preset;
    }

    /** @return array<string, array{label: string, fields: array<int, array<string, mixed>>}> */
    public static function sandboxSchema(): array
    {
        return self::load('sandbox-schema');
    }

    /** Schema fields keyed by their dotted key. @return array<string, array<string, mixed>> */
    public static function sandboxFields(): array
    {
        if (! isset(self::$cache['sandbox-fields'])) {
            $fields = [];
            foreach (self::sandboxSchema() as $group) {
                foreach ($group['fields'] as $field) {
                    $fields[$field['key']] = $field;
                }
            }
            self::$cache['sandbox-fields'] = $fields;
        }

        return self::$cache['sandbox-fields'];
    }

    /** @return array<int, array<string, mixed>> */
    public static function locationPresets(): array
    {
        return self::load('location-presets');
    }

    /** @return array<string, mixed> */
    public static function iniFields(): array
    {
        return self::load('ini-fields');
    }
}
