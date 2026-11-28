<?php

declare(strict_types=1);

/**
 * Standalone verification script for ZomboidLuaSerializer & ZomboidConfigService helpers.
 * Run on the Pelican host (PHP 8.2+): php tests/PluginFeaturesTest.php
 */

require dirname(__DIR__) . '/src/Services/ZomboidLuaSerializer.php';

use ZomboidConfigManager\Services\ZomboidLuaSerializer;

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

fwrite(STDOUT, "All PluginFeaturesTest assertions passed.\n");
