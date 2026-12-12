<?php

declare(strict_types=1);

/** Standalone: php tests/WorkshopParsingTest.php */
$root = dirname(__DIR__);
require $root . '/src/Workshop/SteamWorkshop.php';
require $root . '/src/Updates/SteamManifests.php';

use ZomboidConfigManager\Updates\SteamManifests;
use ZomboidConfigManager\Workshop\SteamWorkshop;

function assertTrue(bool $cond, string $message): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

assertTrue(SteamWorkshop::parseWorkshopId('2875848298') === '2875848298', 'plain id');
assertTrue(SteamWorkshop::parseWorkshopId('https://steamcommunity.com/sharedfiles/filedetails/?id=2875848298&x=1') === '2875848298', 'url id');
assertTrue(SteamWorkshop::parseWorkshopId('hello') === null, 'garbage');
assertTrue(SteamWorkshop::extractModIds("[b]Mod ID:[/b] Foo\nWorkshop ID: 1\nMod ID: Bar") === ['Foo', 'Bar'], 'mod ids');
assertTrue(SteamManifests::parseBuildId('"AppState" { "buildid" "26486687" }') === 26486687, 'build');
assertTrue(SteamManifests::parseBuildId('nonsense') === null, 'no build');
$acf = '"AppWorkshop" { "WorkshopItemsInstalled" { "2142622992" { "size" "1" "timeupdated" "1785664447" } "2503622437" { "timeupdated" "1797059912" } } "WorkshopItemDetails" { "2142622992" { "timeupdated" "1" } } }';
assertTrue(SteamManifests::parseWorkshopTimes($acf) === ['2142622992' => 1785664447, '2503622437' => 1797059912], 'only the Installed block');
assertTrue(SteamManifests::parseWorkshopTimes('"AppWorkshop" { "WorkshopItemsInstalled" { "1" {') === [], 'unbalanced -> empty');

// Build 42 servers usually run the "unstable" beta branch (review finding 4)
$beta = '"AppState" { "buildid" "26486687" "UserConfig" { "language" "english" "BetaKey" "unstable" } "MountedConfig" { "language" "english" "BetaKey" "unstable" } }';
assertTrue(SteamManifests::parseBranch($beta) === 'unstable', 'beta branch');
assertTrue(SteamManifests::parseBranch('"AppState" { "buildid" "1" "UserConfig" { "language" "english" } }') === 'public', 'no BetaKey = public');
assertTrue(SteamManifests::parseBranch('"AppState" { "UserConfig" { "BetaKey" "" } }') === 'public', 'empty BetaKey = public');
assertTrue(SteamManifests::parseBranch('"AppState" { "UserConfig" { "BetaKey" "bad branch;x" } }') === 'public', 'odd names rejected');

echo "All WorkshopParsingTest assertions passed.\n";
