<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use ZomboidConfigManager\Workshop\ModList;

$fs = fakeFiles();
$server = fakeServer();

// plan: candidates and disabled entries skipped, order kept, extra ids appended, unique
$data = ['mods' => [
    ['workshop_id' => '1', 'mod_ids' => ['A', 'B'], 'selected_mod_ids' => ['A'], 'enabled' => true],
    ['workshop_id' => '2', 'mod_ids' => ['C'], 'enabled' => false],
    ['workshop_id' => '3', 'mod_ids' => ['D'], 'enabled' => true, 'status' => 'candidate'],
    ['workshop_id' => '4', 'mod_ids' => ['A', 'E'], 'enabled' => true],
], 'extra_mod_ids' => ['X']];
assertTrue(ModList::plan($data) === ['workshop_ids' => ['1', '4'], 'mod_ids' => ['A', 'E', 'X']], 'plan');

// applyToIni writes only Mods=/WorkshopItems= into the chosen save and keeps other keys
$fs->files['.cache/Server/BTBZomb1.ini'] = "PVP=true\nMods=old\nWorkshopItems=9\n";
$fs->files['.cache/Server/btbtest.ini'] = "Mods=keep\n";
app(ModList::class)->applyToIni($server, 'BTBZomb1', $data);
$ini = $fs->files['.cache/Server/BTBZomb1.ini'];
assertTrue(str_contains($ini, 'Mods=A;E;X') && str_contains($ini, 'WorkshopItems=1;4') && str_contains($ini, 'PVP=true'), 'writes chosen save: ' . $ini);
assertTrue($fs->files['.cache/Server/btbtest.ini'] === "Mods=keep\n", 'other save untouched');
assertTrue(json_decode($fs->files['.zomboid-workshop.json'], true)['last_apply']['ini']['mod_ids'] === ['old'], 'undo snapshot');

// readIni of the chosen save
assertTrue(app(ModList::class)->readIni($server, 'BTBZomb1') === ['workshop_ids' => ['1', '4'], 'mod_ids' => ['A', 'E', 'X']], 'readIni');

// empty ini refuses and writes nothing (Review Focus 1)
$fs->files['.cache/Server/Empty.ini'] = '';
$before = $fs->writes;
try {
    app(ModList::class)->applyToIni($server, 'Empty', $data);
    assertTrue(false, 'empty ini must throw');
} catch (RuntimeException) {
}
assertTrue($fs->files['.cache/Server/Empty.ini'] === '' && $fs->writes === $before, 'nothing written for empty ini');
try {
    app(ModList::class)->readIni($server, 'Missing');
    assertTrue(false, 'missing ini must throw');
} catch (RuntimeException) {
}

// undo restores the ini of the save that was written, then the window closes
$loaded = app(ModList::class)->load($server);
assertTrue(app(ModList::class)->canUndoApply($server, $loaded), 'undo window open (no boot since)');
app(ModList::class)->undoApply($server, 'BTBZomb1', $loaded);
assertTrue(str_contains($fs->files['.cache/Server/BTBZomb1.ini'], 'Mods=old') && str_contains($fs->files['.cache/Server/BTBZomb1.ini'], 'WorkshopItems=9'), 'undo restored');
assertTrue(! app(ModList::class)->canUndoApply($server, app(ModList::class)->load($server)), 'undo window closed');

// mergeFromIni: ini items become active in ini order, unknown list items disabled, unclaimed ids kept as extras
$r = ModList::mergeFromIni(
    ['mods' => [['workshop_id' => '7', 'mod_ids' => ['Z'], 'enabled' => true]], 'extra_mod_ids' => []],
    ['workshop_ids' => ['5'], 'mod_ids' => ['M', 'Lone']],
    ['5' => ['title' => 'Five', 'description' => 'Mod ID: M']],
    ['5' => []]
);
assertTrue($r['data']['mods'][0]['workshop_id'] === '5' && $r['data']['mods'][0]['selected_mod_ids'] === ['M'] && $r['data']['mods'][0]['title'] === 'Five', 'imported');
assertTrue($r['data']['mods'][1]['enabled'] === false && $r['disabled'] === 1, 'disabled leftover');
assertTrue($r['extras'] === ['Lone'] && $r['data']['extra_mod_ids'] === ['Lone'] && $r['imported'] === 1, 'extras');

// scanModIdsOnDisk reads mod.info in the B42 layout
$fs->files['steamapps/workshop/content/108600/5/mods/Five/42/mod.info'] = "name=Five\nid=M\n";
$fs->files['steamapps/workshop/content/108600/5/mods/Five/mod.info'] = "id=M\n";
assertTrue(app(ModList::class)->scanModIdsOnDisk($server, '5') === ['M'], 'scan disk ids');

// world guard: unknown world is null (not "none"); known world reports what a save would drop
$world = app(ZomboidConfigManager\Workshop\WorldMods::class);
$world->forget($server, 'BTBZomb1');
assertTrue($world->victims($server, 'BTBZomb1', $data) === null, 'unknown world -> null');
$fs->files['.cache/Saves/Multiplayer/BTBZomb1/WorldDictionaryReadable.lua'] = "{ modID = \"pz-vanilla\", }\n{ modID = \"E\", }\n{ modID = \"Gone\", }";
$world->forget($server, 'BTBZomb1');
assertTrue($world->victims($server, 'BTBZomb1', $data) === ['Gone'], 'victims');
assertTrue($world->entryModsInWorld($server, 'BTBZomb1', $data['mods'][3]) === ['E'], 'entry in world');

// Build 42 writes Mods= ids with a leading backslash (review finding 9)
$fs->files['.cache/Server/B42.ini'] = "Mods=\\ModA;\\ModB;\\Loose\nWorkshopItems=111;222\n";
assertTrue(app(ModList::class)->readIni($server, 'B42') === ['workshop_ids' => ['111', '222'], 'mod_ids' => ['ModA', 'ModB', 'Loose']], 'backslashes stripped on read');
$r = ModList::mergeFromIni(['mods' => [], 'extra_mod_ids' => []], app(ModList::class)->readIni($server, 'B42'), [], ['111' => ['ModA'], '222' => ['ModB']]);
assertTrue($r['data']['mods'][0]['selected_mod_ids'] === ['ModA'] && $r['data']['mods'][1]['selected_mod_ids'] === ['ModB'] && $r['extras'] === ['Loose'], 'B42 import selects ids');
$r['data']['mods'][] = ['workshop_id' => '333', 'mod_ids' => ['ModC'], 'enabled' => true];
app(ModList::class)->applyToIni($server, 'B42', $r['data']);
assertTrue(str_contains($fs->files['.cache/Server/B42.ini'], 'Mods=\\ModA;\\ModB;\\ModC;\\Loose'), 'written back in the backslash form: ' . $fs->files['.cache/Server/B42.ini']);
$fs->files['.cache/Saves/Multiplayer/B42/WorldDictionaryReadable.lua'] = "{ modID = \"ModA\", }";
$world->forget($server, 'B42');
assertTrue($world->victims($server, 'B42', $r['data']) === [], 'no false world warnings');

// finding 10: writing a test server's ini lists leaves its own mod list file alone
$hml = fakeServer(990002, 'HmlSave');
$fs->files['.cache/Server/HmlSave.ini'] = "Mods=Own\nWorkshopItems=999\n";
$fs->files['.zomboid-workshop.json'] = '{"mods":[{"workshop_id":"999","mod_ids":["Own"],"enabled":true}],"extra_mod_ids":[]}';
$jsonBefore = $fs->files['.zomboid-workshop.json'];
app(ModList::class)->writeIniLists($hml, 'HmlSave', ['workshop_ids' => ['1', '4'], 'mod_ids' => ['A', 'E']]);
assertTrue(str_contains($fs->files['.cache/Server/HmlSave.ini'], 'Mods=A;E') && $fs->files['.zomboid-workshop.json'] === $jsonBefore, 'only the ini lists are written');

// finding 7: files of an item the server still loads are not deleted
$fs->files['.cache/Server/BTBZomb1.ini'] = "Mods=A\nWorkshopItems=1;4\n";
assertTrue(app(ModList::class)->safeToDeleteFiles($server, 'BTBZomb1', '4') === false, 'still in WorkshopItems -> keep files');
assertTrue(app(ModList::class)->safeToDeleteFiles($server, 'BTBZomb1', '7') === true, 'not loaded -> may delete');
$fs->failReads = true;
assertTrue(app(ModList::class)->safeToDeleteFiles($server, 'BTBZomb1', '7') === false, 'unknown -> keep files');
$fs->failReads = false;

echo "All ModListTest assertions passed.\n";
