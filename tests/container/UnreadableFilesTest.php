<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use ZomboidConfigManager\Services\SaveRepository;
use ZomboidConfigManager\Workshop\ModList;

// Review findings 1 and 2: a node that does not answer must never look like an empty or missing file.
$fs = fakeFiles();
$server = fakeServer();
$fs->files['.zomboid-workshop.json'] = json_encode(['mods' => [['workshop_id' => '1', 'mod_ids' => ['A'], 'enabled' => true]]]);
$fs->files['.cache/Server/BTBZomb1.ini'] = "PVP=true\nMods=A\nWorkshopItems=1\n";

$fs->failReads = true;
$threw = false;
try {
    app(ModList::class)->load($server);
} catch (RuntimeException) {
    $threw = true;
}
assertTrue($threw, 'unreadable list throws instead of returning an empty list');
$threw = false;
try {
    app(ModList::class)->exists($server);
} catch (RuntimeException) {
    $threw = true;
}
assertTrue($threw, 'unreadable list is not "missing"');

$threw = false;
try {
    app(SaveRepository::class)->setIniKeys($server, 'BTBZomb1', ['Mods' => 'B']);
} catch (RuntimeException) {
    $threw = true;
}
assertTrue($threw && $fs->writes === [], 'setIniKeys refuses to write when the ini read fails');

// a genuinely missing file is still fine: empty list, and setIniKeys may create a new ini
$fs->failReads = false;
unset($fs->files['.zomboid-workshop.json']);
assertTrue(app(ModList::class)->exists($server) === false && app(ModList::class)->load($server)['mods'] === [], 'missing list = empty');
app(SaveRepository::class)->setIniKeys($server, 'NewSave', ['Mods' => 'B']);
assertTrue(str_contains($fs->files['.cache/Server/NewSave.ini'] ?? '', 'Mods=B'), 'new ini created');

echo "All UnreadableFilesTest assertions passed.\n";
