<?php

declare(strict_types=1);

/**
 * Offline copies and waiting changes, end to end against a stand-in node. Only runs on a local sqlite test panel with
 * server 24 on a node that answers on port 8080. "Offline" = the node's port is changed to one nobody listens on.
 */
chdir('/var/www/html');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (config('app.env') !== 'local' || config('database.default') !== 'sqlite') {
    exit("Refusing to run outside a local test panel.\n");
}

use App\Models\Server;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use ZomboidConfigManager\Filament\Server\Pages\PzModsPage;
use ZomboidConfigManager\Filament\Server\Pages\PzOverviewPage;
use ZomboidConfigManager\Filament\Server\Pages\PzSandboxPage;
use ZomboidConfigManager\Filament\Server\Pages\PzServerSettingsPage;
use ZomboidConfigManager\Filament\Server\Pages\PzSpawnsPage;
use ZomboidConfigManager\Filament\Server\Widgets\ServerModsTable;
use ZomboidConfigManager\Support\IniCodec;
use ZomboidConfigManager\Support\OfflineCopy;
use ZomboidConfigManager\Support\OfflineSync;
use ZomboidConfigManager\ZomboidConfigManagerPlugin;

$bad = 0;
function ok(string $what, bool $pass): void
{
    global $bad;
    echo($pass ? 'ok   ' : 'FAIL ') . $what . "\n";
    $bad += $pass ? 0 : 1;
}

$uuid = Server::findOrFail(24)->uuid;
$root = "/pelican-data/fakefs/{$uuid}/";
$ini = $root . '.cache/Server/servertest.ini';
$lua = $root . '.cache/Server/servertest_SandboxVars.lua';
$list = $root . '.zomboid-workshop.json';
$store = "/pelican-data/zomboid-config-manager/offline/{$uuid}.bin";
$start = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
    $start[$f->getPathname()] = file_get_contents($f->getPathname());
}

/** Starts a "new request": nothing remembered from the previous one. */
function fresh(bool $keepDown = false): Server
{
    global $on;
    app(OfflineCopy::class)->flush();
    app()->forgetScopedInstances();
    if (! $keepDown) {
        Cache::flush();
    }
    config(['zomboid-config-manager.offline_copy' => $on]);
    auth()->login(User::first());
    $server = Server::findOrFail(24);
    Filament::setCurrentPanel(Filament::getPanel('server'));
    Filament::setTenant($server, true);

    return $server;
}
function node(bool $up): void
{
    DB::table('nodes')->update(['daemon_connect' => $up ? 8080 : 8999]);
}
function reset_all(): void
{
    global $start, $root, $uuid;
    node(true);
    app(OfflineCopy::class)->forget($uuid);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
        if (! isset($start[$f->getPathname()])) {
            unlink($f->getPathname());
        }
    }
    foreach ($start as $p => $c) {
        file_put_contents($p, $c);
    }
}
function tick(): string
{
    fresh();
    Artisan::call('zomboid-config-manager:offline-tick');

    return Artisan::output();
}
/** Presses a button of the mod table, and Confirm when it asks. */
function tap_mod(string $action, ?string $row = null): void
{
    $t = Livewire::test(ServerModsTable::class, ['save' => 'servertest'])->call('mountAction', $action, [], ['table' => true] + ($row === null ? [] : ['recordKey' => $row]));
    if ($t->get('mountedActions') !== []) {
        $t->call('callMountedAction');
    }
}
function waiting(): array
{
    global $uuid;

    return app(OfflineSync::class)->items(fresh());
}
$v = fn (string $key) => IniCodec::parse((string) file_get_contents($ini))[$key] ?? null;
$say = function (string $key, string $value) use ($ini): void {
    file_put_contents($ini, preg_replace("/^{$key}=.*$/m", "{$key}={$value}", (string) file_get_contents($ini)));
};
$name = $v('PublicName');
Filament::setCurrentPanel(Filament::getPanel('server'));
Filament::getPanel('server')->boot();
DB::table('notifications')->delete();
DB::table('jobs')->delete();

echo "== switched off\n";
$on = false;
reset_all();
tick();
ok('nothing is stored', ! is_file($store));
node(false);
fresh();
$html = Livewire::test(PzServerSettingsPage::class)->html();
ok('an offline server shows the old error', str_contains($html, "Can&#039;t reach the game server") && ! str_contains($html, $name));
ok('still nothing stored', ! is_file($store));

echo "== copy and view\n";
$on = true;
reset_all();
node(false);
fresh();
$html = Livewire::test(PzServerSettingsPage::class)->html();
ok('without a copy the page says so', str_contains($html, 'no saved copy yet'));
node(true);
$out = tick();
ok('the background run copies the files: ' . trim($out), str_contains($out, 'copied'));
ok('the copy is encrypted', is_file($store) && ! str_contains((string) file_get_contents($store), $name) && (fileperms($store) & 0777) === 0600);
node(false);
foreach ([PzServerSettingsPage::class, PzSandboxPage::class, PzSpawnsPage::class, PzOverviewPage::class, PzModsPage::class] as $page) {
    fresh();
    $html = Livewire::test($page)->html();
    ok(class_basename($page) . ' opens from the copy', str_contains($html, 'Server offline') && ! str_contains($html, "Can&#039;t reach") && ! str_contains($html, 'did not answer'));
}
fresh();
$p = Livewire::test(PzServerSettingsPage::class);
ok('it shows the real values', $p->get('data.ini.PublicName') === $name);
ok('save says it syncs later', str_contains($p->html(), 'Save and sync later'));
ok('restart is hidden', $p->instance()->getAction('saveRestart')?->isHidden() ?? true);
fresh();
$p = Livewire::test(PzOverviewPage::class)->html();
ok('create and delete are hidden', ! str_contains($p, 'New save') && ! str_contains($p, 'Delete this save'));

echo "== change while offline, other settings changed on the server\n";
fresh();
Livewire::test(PzServerSettingsPage::class)->set('data.ini.PublicName', 'Later')->call('save');
ok('the server file is untouched', $v('PublicName') === $name);
ok('one change waits', count(waiting()) === 1);
ok('it lists the setting', str_contains(implode('|', array_values(waiting())[0]['lines']), 'PublicName: ' . mb_strimwidth($name, 0, 60, '…') . ' → Later'));
fresh();
ok('reopening shows the change', Livewire::test(PzServerSettingsPage::class)->get('data.ini.PublicName') === 'Later');
fresh();
Livewire::test(PzSandboxPage::class)->set('data.sandbox.Zombies', 2)->call('save');
fresh();
Livewire::test(PzSpawnsPage::class)->set('data.towns', ['Riverside, KY', 'West Point, KY'])->call('save');
fresh();
tap_mod('toggle', '2');
fresh();
tap_mod('move_down', '0');
fresh();
tap_mod('apply');
ok('settings, sandbox, spawns and mods wait: ' . implode(', ', array_column(waiting(), 'label')), count(waiting()) === 4);
ok('nothing reached the server', file_get_contents($lua) === $start[$lua] && file_get_contents($list) === $start[$list] && file_get_contents($ini) === $start[$ini]);
// The game rewrites its ini on boot (comments, other order) and someone raises MaxPlayers.
file_put_contents($ini, "# Players can hurt and kill other players\nMaxPlayers=20\n" . preg_replace('/^MaxPlayers=.*\n/m', '', (string) file_get_contents($ini)) . "NewKey=1\n");
file_put_contents($lua, str_replace('DayLength = 3', 'DayLength = 4', (string) file_get_contents($lua)));
ok('a run while offline sends nothing', str_contains(tick(), 'offline') && count(waiting()) === 4);
node(true);
echo '     ' . trim(tick()) . "\n";
ok('my setting arrived', $v('PublicName') === 'Later');
ok('the server\'s own changes are kept', $v('MaxPlayers') === '20' && $v('NewKey') === '1' && str_contains((string) file_get_contents($ini), '# Players can hurt'));
ok('sandbox merged', str_contains((string) file_get_contents($lua), 'Zombies = 2') && str_contains((string) file_get_contents($lua), 'DayLength = 4'));
ok('spawn towns arrived', str_contains((string) file_get_contents($root . '.cache/Server/servertest_spawnregions.lua'), 'West Point') && ! str_contains((string) file_get_contents($root . '.cache/Server/servertest_spawnregions.lua'), 'Muldraugh'));
$saved = json_decode((string) file_get_contents($list), true)['mods'];
ok('mod order and on/off arrived', $saved[0]['workshop_id'] === '2487022075' && ! collect($saved)->firstWhere('workshop_id', '2169435993')['enabled']);
ok('Mods= arrived', str_starts_with((string) $v('WorkshopItems'), '2487022075;2875848298') && ! str_contains((string) $v('WorkshopItems'), '2169435993'));
ok('nothing waits any more', waiting() === []);
ok('the server\'s files were backed up first', count(glob($root . 'zomboid-config-backups/*servertest.ini')) === 1);
Artisan::call('queue:work', ['--stop-when-empty' => true, '--queue' => 'high,standard,low,default']);
ok('the person was told', DB::table('notifications')->where('data', 'like', '%your changes were sent%')->count() === 1);
$before = file_get_contents($ini);
tick();
ok('a second run changes nothing', file_get_contents($ini) === $before);

tap_mod('toggle', '0');
ok('online, switching off an unused mod asks nothing', count(array_filter(json_decode((string) file_get_contents($list), true)['mods'], fn ($m) => ! $m['enabled'])) === 2 && waiting() === []);

echo "== the same setting changed in both places\n";
foreach (['mine' => 'Mine', 'theirs' => 'Theirs'] as $side => $expect) {
    reset_all();
    tick();
    node(false);
    fresh();
    Livewire::test(PzServerSettingsPage::class)->set('data.ini.PublicName', 'Mine')->set('data.ini.MaxPlayers', 8)->call('save');
    $say('PublicName', 'Theirs');
    node(true);
    tick();
    ok('nothing is overwritten, the rest is sent', $v('PublicName') === 'Theirs' && $v('MaxPlayers') === '8');
    $item = array_values(waiting())[0];
    ok('it asks: ' . implode('|', $item['lines']), $item['clash'] && $item['lines'] === ['PublicName: yours Mine, server Theirs']);
    tick();
    ok('it keeps asking, without sending', $v('PublicName') === 'Theirs' && array_values(waiting())[0]['clash']);
    fresh();
    $p = Livewire::test(PzServerSettingsPage::class);
    ok('the page asks for a choice', str_contains($p->html(), 'your choice is needed') && $p->get('data.ini.PublicName') === 'Theirs');
    $key = array_key_first(app(OfflineSync::class)->items(Server::find(24)));
    app(OfflineSync::class)->prefer(Server::find(24), $key, $side, 1);
    tick();
    ok("choosing {$side} gives {$expect}", $v('PublicName') === $expect && $v('MaxPlayers') === '8' && waiting() === []);
}
reset_all();
tick();
node(false);
fresh();
Livewire::test(PzSpawnsPage::class)->set('data.towns', ['West Point, KY'])->call('save');
$regions = $root . '.cache/Server/servertest_spawnregions.lua';
file_put_contents($regions, str_replace('Riverside', 'Rosewood', (string) file_get_contents($regions)));
$theirs = file_get_contents($regions);
node(true);
tick();
ok('spawns changed on both sides: nothing of them is written', file_get_contents($regions) === $theirs && ! is_dir($root . 'media') && array_values(waiting())[0]['clash']);
app(OfflineSync::class)->prefer(Server::find(24), 'spawns', 'theirs', 1);
tick();
ok('keeping the server\'s spawns leaves them alone', file_get_contents($regions) === $theirs && waiting() === []);

echo "== a machine that is down\n";
reset_all();
tick();
node(false);
tick();
$copy = fn () => app(OfflineCopy::class);
ok('the background run remembers that it is down', $copy()->isDown(fresh(true)));
$hits = 0;
\Illuminate\Support\Facades\Event::listen(\Illuminate\Http\Client\Events\RequestSending::class, function () use (&$hits) { $hits++; });
Livewire::test(PzServerSettingsPage::class);
ok('so a page opens without asking it', $hits === 0);
node(true);
fresh(true);
Artisan::call('zomboid-config-manager:offline-tick');
ok('and notices when it is back', ! $copy()->isDown(fresh(true)));

echo "== other situations\n";
reset_all();
tick();
node(false);
fresh();
$p = Livewire::test(PzSandboxPage::class)->set('data.sandbox.Zombies', 1);
file_put_contents($lua, str_replace('DayLength = 3', 'DayLength = 5', (string) file_get_contents($lua)));
node(true);
fresh();
$p->call('save');
ok('a page opened offline and saved online keeps the server\'s changes', str_contains((string) file_get_contents($lua), 'Zombies = 1') && str_contains((string) file_get_contents($lua), 'DayLength = 5') && waiting() === []);

fresh();
$p = Livewire::test(PzServerSettingsPage::class)->set('data.ini.PublicName', 'Dropped');
node(false);
fresh();
$p->call('save');
ok('a page opened online and saved offline waits', $v('PublicName') !== 'Dropped' && count(waiting()) === 1);
app(OfflineSync::class)->cancel(Server::find(24), (string) array_key_first(waiting()));
node(true);
tick();
ok('a cancelled change is not sent', $v('PublicName') === $name && waiting() === []);

node(false);
fresh();
Livewire::test(PzServerSettingsPage::class)->set('data.ini.PublicName', 'X')->call('save');
fresh();
Livewire::test(PzServerSettingsPage::class)->set('data.ini.PublicName', $name)->call('save');
ok('changing it back leaves nothing waiting', waiting() === []);

fresh();
Livewire::test(PzServerSettingsPage::class)->set('data.ini.Password', 'hunter2')->call('save');
ok('passwords are hidden in the list', ! str_contains(json_encode(waiting()), 'hunter2') && str_contains(json_encode(waiting(), JSON_UNESCAPED_UNICODE), '(hidden)'));
app(OfflineCopy::class)->changeWaiting(fresh(), fn ($w) => array_map(fn ($c) => ['by' => 2] + $c, $w));
node(true);
tick();
ok('changes of someone without access are not sent', $v('Password') !== 'hunter2' && array_values(waiting())[0]['clash']);

fresh();
(new ZomboidConfigManagerPlugin())->saveSettings(['offline_copy' => false]);
ok('it cannot be switched off while changes wait', (bool) config('zomboid-config-manager.offline_copy') && is_file($store));
app(OfflineSync::class)->cancel(Server::find(24), (string) array_key_first(waiting()));
fresh();
(new ZomboidConfigManagerPlugin())->saveSettings(['offline_copy' => false]);
ok('switching it off deletes the copies', ! config('zomboid-config-manager.offline_copy') && ! is_file($store));

reset_all();
app()->terminate();
echo $bad === 0 ? "All OfflineTest checks passed.\n" : "{$bad} FAILED\n";
exit($bad === 0 ? 0 : 1);
