<?php

declare(strict_types=1);

/**
 * Standalone verification script for ZomboidLuaSerializer & ZomboidConfigService helpers.
 * Run on the Pelican host (PHP 8.2+): php tests/PluginFeaturesTest.php
 */

$root = dirname(__DIR__);
foreach (['Services/ZomboidLuaSerializer.php', 'Support/IniCodec.php', 'Support/LuaPatch.php', 'Support/Names.php', 'Support/ServerFiles.php', 'Services/Defaults.php', 'Services/SandboxTypes.php', 'Services/SpawnService.php'] as $f) {
    require $root . '/src/' . $f;
}

use ZomboidConfigManager\Services\Defaults;
use ZomboidConfigManager\Services\SandboxTypes;
use ZomboidConfigManager\Services\SpawnService;
use ZomboidConfigManager\Services\ZomboidLuaSerializer;
use ZomboidConfigManager\Support\IniCodec;
use ZomboidConfigManager\Support\LuaPatch;
use ZomboidConfigManager\Support\Names;

function assertTrue(bool $cond, string $message): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$serializer = new ZomboidLuaSerializer();

// 1. SpawnRegions disabled flag & custom serverfile roundtrip
$regions = [
    ['name' => 'Muldraugh, KY', 'type' => 'file', 'path' => 'media/maps/Muldraugh, KY/spawnpoints.lua', 'enabled' => true],
    ['name' => 'Custom Hideout', 'type' => 'serverfile', 'path' => 'custom_hideout_spawnpoints.lua', 'enabled' => false],
];
$regionsLua = $serializer->serializeSpawnRegions($regions);
$parsedRegions = $serializer->parseSpawnRegions($regionsLua);
assertTrue(count($parsedRegions) === 2, 'SpawnRegions count mismatch');
assertTrue(($parsedRegions[0]['enabled'] ?? false) === true, 'First region should be enabled');
assertTrue(($parsedRegions[1]['enabled'] ?? true) === false, 'Disabled @disabled region should stay disabled');
assertTrue(($parsedRegions[1]['type'] ?? '') === 'serverfile', 'Second region should be serverfile');

// 2. SpawnPoints @pin labels + posZ + @disabled roundtrip
$points = [
    ['name' => 'Gatehouse', 'profession' => 'unemployed', 'worldX' => 27, 'worldY' => 39, 'posX' => 130, 'posY' => 35, 'posZ' => 2, 'enabled' => true],
    ['name' => 'Disabled Pin', 'profession' => 'policeofficer', 'worldX' => 36, 'worldY' => 33, 'posX' => 80, 'posY' => 140, 'posZ' => 0, 'enabled' => false],
];
$pointsLua = $serializer->serializeSpawnPoints($points);
$parsedPoints = $serializer->parseSpawnPoints($pointsLua);
assertTrue(count($parsedPoints) === 2, 'SpawnPoints count mismatch');
assertTrue($parsedPoints[0]['name'] === 'Gatehouse', 'Pin label @pin lost');
assertTrue(($parsedPoints[0]['enabled'] ?? false) === true, 'First pin should be enabled');
assertTrue($parsedPoints[0]['posZ'] === 2, 'posZ roundtrip mismatch');
assertTrue($parsedPoints[1]['profession'] === 'policeofficer', 'Profession mismatch');
assertTrue(($parsedPoints[1]['enabled'] ?? true) === false, 'Disabled @disabled pin should stay disabled');

// 3. SandboxVars mod table roundtrip
$vars = [
    'VERSION' => 6,
    'Zombies' => 4,
    'CustomMod' => ['DropRate' => 1.5, 'EnableExtra' => true],
];
$varsLua = $serializer->serializeSandboxVars($vars);
$parsedVars = $serializer->parseSandboxVars($varsLua);
assertTrue(($parsedVars['CustomMod']['DropRate'] ?? null) === 1.5, 'Mod float setting mismatch');
assertTrue(($parsedVars['CustomMod']['EnableExtra'] ?? null) === true, 'Mod bool setting mismatch');

// 4. Ini: round trip keeps comments/order, is stable, and the three-way merge keeps outside edits
$raw = "# Players can hurt\nPVP=true\n\nMods=A;B\nPublicName=Old\n";
assertTrue(IniCodec::serialize(IniCodec::parse($raw), $raw) === $raw, 'Ini round trip changed the file');
assertTrue(IniCodec::serialize(IniCodec::parse($raw), IniCodec::serialize(IniCodec::parse($raw), $raw)) === $raw, 'Ini serialize is not stable');
$loaded = IniCodec::parse($raw);
$disk = array_merge($loaded, ['Mods' => 'A;B;C']);            // Mod Manager changed Mods= meanwhile
$edited = array_merge($loaded, ['PublicName' => 'New']);       // user changed only the name
$merged = IniCodec::merge($disk, $loaded, $edited);
assertTrue($merged['Mods'] === 'A;B;C' && $merged['PublicName'] === 'New', 'Three-way ini merge lost a change');
unset($edited['PVP']);
$out = IniCodec::serialize(IniCodec::merge($disk, $loaded, $edited), $raw, true);
assertTrue(! str_contains($out, 'PVP=') && str_contains($out, '# Players can hurt'), 'Deleting a key did not remove its line');

// 5. Defaults load and keep their shape
assertTrue(str_contains(Defaults::iniRaw(), 'PVP='), 'Default ini missing');
assertTrue(isset(Defaults::sandbox()['ZombieLore']), 'Default sandbox missing');
assertTrue(str_contains(Defaults::goobers('MySave')['spawnregionsRaw'], 'MySave_spawnpoints.lua') || ! str_contains(Defaults::goobers()['spawnregionsRaw'], 'serverfile'), 'Goobers save name not applied');
assertTrue(count(Defaults::sandboxFields()) > 50 && isset(Defaults::sandboxFields()['ZombieLore.Speed']), 'Sandbox schema missing');
assertTrue(count(Defaults::locationPresets()) > 20, 'Location presets missing');
foreach (Defaults::iniFields()['sandbox_easy'] as $keys) {
    foreach ($keys as $key) {
        assertTrue(isset(Defaults::sandboxFields()[$key]) || data_get_plain(Defaults::sandbox(), $key) !== null, "Easy sandbox key {$key} unknown");
    }
}
$typed = SandboxTypes::normalize(['Zombies' => '3', 'ZombieLore' => ['Speed' => '2.0'], 'MultiHitZombies' => 'true', 'Mod' => ['X' => '1.5']], ['Mod.X' => 'float']);
assertTrue($typed['Zombies'] === 3 && $typed['ZombieLore']['Speed'] === 2 && $typed['MultiHitZombies'] === true && $typed['Mod']['X'] === 1.5, 'Sandbox type casting wrong');

// 6. Pins, names and coordinates
$pin = SpawnService::pinFromTile(8130, 11735, 1, 'Fire station');
assertTrue($pin['worldX'] === 31 && $pin['posX'] === 194 && $pin['worldY'] === 45 && $pin['posY'] === 215, 'Tile -> cell conversion wrong');
assertTrue(SpawnService::tileOf($pin) === ['x' => 8130, 'y' => 11735, 'z' => 1], 'Cell -> tile conversion wrong');
assertTrue(SpawnService::parseCoordinates('https://projectzomboidmap.com/#8455x11738x5') === ['x' => 8455, 'y' => 11738, 'z' => null], 'Map link not parsed');
assertTrue(SpawnService::parseCoordinates('8130, 11735, 2') === ['x' => 8130, 'y' => 11735, 'z' => 2], 'Plain coordinates not parsed');
assertTrue(SpawnService::parseCoordinates('nothing here') === null, 'Garbage parsed as coordinates');
assertTrue(Names::luaFile('../../etc/passwd') === 'passwd.lua' && Names::luaFile('a b.LUA') === 'a_b.lua', 'Lua file name not sanitised');
assertTrue(Names::save('my save/..') === 'my_save_..', 'Save name not sanitised');
assertTrue(SpawnService::fileForRegionName('Twiggy\'s Bar') === 'custom_twiggy_s_bar_spawnpoints.lua', 'Region file name wrong');
assertTrue(count(SpawnService::mergePins([$pin], [$pin, SpawnService::pinFromTile(1, 2, 0)])) === 2, 'Pin merge did not dedupe');

// 7. Map transform (same formula as resources/dist/pz-map.js), checked against the B42.20 map geometry
$info = ['x0' => 1036288, 'y0' => -139296, 'sqr' => 128];
$toPx = fn ($x, $y, $z) => [$info['x0'] + ($x - $y) * $info['sqr'] / 2, $info['y0'] + ($x + $y) * $info['sqr'] / 4 - 1.5 * $info['sqr'] * $z];
$toWorld = function ($px, $py, $z) use ($info) {
    $a = $px - $info['x0'];
    $b = $py - $info['y0'] + 1.5 * $info['sqr'] * $z;

    return [(int) round($a / $info['sqr'] + 2 * $b / $info['sqr']), (int) round(2 * $b / $info['sqr'] - $a / $info['sqr'])];
};
[$px, $py] = $toPx(8130, 11735, 0);
assertTrue((int) $px === 805568 && (int) $py === 496384, 'World -> pixel transform wrong');
assertTrue($toWorld($px, $py, 0) === [8130, 11735], 'Pixel -> world transform wrong');
assertTrue($toWorld(...[...$toPx(10880, 10040, 2), 2]) === [10880, 10040], 'Transform wrong on an upper floor');

// 8. SandboxVars saves keep the game's comments and layout
$lua = "SandboxVars = {\n    VERSION = 6,\n    -- Zombie count. Default = Normal\n    Zombies = 4,\n    StartYear = 1, -- trailing note\n    ZombieLore = {\n        -- Speed\n        Speed = 2,\n        Name = \"a, b -- c\",\n    },\n    Neg = -1,\n}\n";
$old = $serializer->parseSandboxVars($lua);
assertTrue(LuaPatch::patch($lua, $old, $old) === $lua, 'Unchanged patch altered the file');
$new = $old; $new['Zombies'] = 2; $new['ZombieLore']['Speed'] = 3; $new['ZombieLore']['Name'] = 'x'; $new['Neg'] = -5; $new['StartYear'] = 2;
$patched = LuaPatch::patch($lua, $old, $new);
assertTrue($patched !== null && str_contains($patched, "-- Zombie count. Default = Normal\n    Zombies = 2,") && str_contains($patched, "StartYear = 2, -- trailing note"), 'Patch lost comments');
assertTrue(LuaPatch::same($serializer->parseSandboxVars($patched), $new), 'Patched file does not parse back to the new values');
$added = $old; $added['NewKey'] = 1;
assertTrue(LuaPatch::patch($lua, $old, $added) === null, 'Added key should force a full rewrite');
assertTrue(LuaPatch::same(['A' => 2], ['A' => 2]) && ! LuaPatch::same(['A' => 2], ['A' => 2.5]), 'LuaPatch::same wrong');

fwrite(STDOUT, "All PluginFeaturesTest assertions passed.\n");

function data_get_plain(array $a, string $key): mixed
{
    foreach (explode('.', $key) as $k) {
        if (! is_array($a) || ! array_key_exists($k, $a)) {
            return null;
        }
        $a = $a[$k];
    }

    return $a;
}
