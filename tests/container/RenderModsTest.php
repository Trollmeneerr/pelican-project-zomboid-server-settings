<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use App\Models\Server;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use ZomboidConfigManager\Filament\Server\Pages\PzModsPage;
use ZomboidConfigManager\Filament\Server\Pages\PzSandboxPage;
use ZomboidConfigManager\Filament\Server\Pages\PzServerSettingsPage;
use ZomboidConfigManager\Filament\Server\Pages\PzSpawnsPage;
use ZomboidConfigManager\Filament\Server\Widgets\FindModsTable;
use ZomboidConfigManager\Filament\Server\Widgets\ServerModsTable;
use ZomboidConfigManager\Filament\Server\Widgets\TestModsTable;
use ZomboidConfigManager\Updates\ServerConsole;

// An in-memory volume shaped like BTBZomboid (the real node may be offline, and nothing must be written to it).
$files = fakeFiles();
$files->files = [
    '.cache/Server/BTBZomb1.ini' => "PublicName=Test\nPVP=true\nMods=tsarslib;SomeLocalOnlyMod\nWorkshopItems=2392709985\n",
    '.cache/Server/btbtest.ini' => "Mods=\nWorkshopItems=\n",
    '.cache/Server/BTBZomb1_SandboxVars.lua' => "SandboxVars = {}\n",
    'steamapps/appmanifest_380870.acf' => '"AppState" { "buildid" "26486687" }',
    'steamapps/workshop/appworkshop_108600.acf' => '"AppWorkshop" { "WorkshopItemsInstalled" { "2392709985" { "timeupdated" "1700000000" } } }',
    'steamapps/workshop/content/108600/2392709985/mods/tsarslib/mod.info' => "name=TsarLib\nid=tsarslib\n",
];
app()->instance(ServerConsole::class, new class implements ServerConsole
{
    public function send(Server $server, string $command): void
    {
        throw new RuntimeException('console used during render');
    }

    public function restart(Server $server): void
    {
        throw new RuntimeException('restart used during render');
    }

    public function players(Server $server): ?int
    {
        return null;
    }

    public function isRunning(Server $server): bool
    {
        return true;
    }
});

$server = Server::findOrFail(24);
$root = User::all()->first(fn (User $u) => $u->isRootAdmin());
auth()->setUser($root);
Filament::setCurrentPanel(Filament::getPanel('server'));
Filament::setTenant($server);

// navigation order
assertTrue(PzModsPage::getNavigationSort() === 51 && PzServerSettingsPage::getNavigationSort() === 52 && PzSandboxPage::getNavigationSort() === 53 && PzSpawnsPage::getNavigationSort() === 54, 'navigation order');
assertTrue(trans('zomboid-config-manager::workshop.sections.find') !== 'zomboid-config-manager::workshop.sections.find', 'strings load');

// root admin: page and every tab render
$html = Livewire::mount(PzModsPage::class);
assertTrue(str_contains($html, 'Zomboid Mods'), 'page renders');
assertTrue(str_contains($html, 'Find mods') && ! str_contains($html, 'workshop.sections'), 'tab labels are real text');
$save = app(ZomboidConfigManager\Services\SaveRepository::class)->eggSaveName($server);
assertTrue($save === 'BTBZomb1', 'boots BTBZomb1');
$jsonWrites = array_values(array_filter($files->writes, fn ($w) => $w !== '.zomboid-workshop.json'));
assertTrue($jsonWrites === [], 'only the list file may be written on first visit: ' . json_encode($files->writes));
assertTrue(in_array('.zomboid-workshop.json', $files->writes, true), 'first visit imports the list');
$imported = json_decode($files->files['.zomboid-workshop.json'], true);
assertTrue(count($imported['mods']) > 0, 'imported entries: ' . count($imported['mods']));
$writesAfterImport = count($files->writes);

foreach (['find', 'test', 'server', 'updates'] as $tab) {
    $page = Livewire::test(PzModsPage::class)->set('activeTab', $tab);
    assertTrue($page->instance() instanceof PzModsPage, "tab {$tab} renders");
}
$updates = (string) Livewire::test(PzModsPage::class)->set('activeTab', 'updates')->html();
assertTrue(str_contains($updates, 'Automatic game updates'), 'updates tab content');
freshRequest();

foreach ([FindModsTable::class, TestModsTable::class, ServerModsTable::class] as $widget) {
    $out = Livewire::mount($widget, ['save' => $save]);
    assertTrue(is_string($out) && $out !== '', class_basename($widget) . ' renders');
}
$serverHtml = Livewire::mount(ServerModsTable::class, ['save' => $save]);
assertTrue(str_contains($serverHtml, $imported['mods'][0]['title']) || str_contains($serverHtml, e($imported['mods'][0]['title'])), 'server table lists the imported mods');
assertTrue(count($files->writes) === $writesAfterImport, 'renders write nothing more');

// the server Console page does not pick up these widgets
$console = new App\Filament\Server\Pages\Console();
$consoleWidgets = array_map(fn ($w) => is_string($w) ? $w : $w->widget, $console->getWidgets());
assertTrue(! array_intersect($consoleWidgets, [FindModsTable::class, TestModsTable::class, ServerModsTable::class]), 'console untouched');

// a subuser with only file.read-content: sees the page, cannot change anything (rolled back afterwards)
DB::beginTransaction();
try {
    $sub = User::forceCreate([
        'uuid' => (string) Illuminate\Support\Str::uuid(),
        'username' => 'zcm-readonly-' . bin2hex(random_bytes(3)),
        'email' => 'zcm-readonly-' . bin2hex(random_bytes(3)) . '@example.invalid',
        'password' => bcrypt(bin2hex(random_bytes(16))),
    ]);
    App\Models\Subuser::forceCreate(['user_id' => $sub->id, 'server_id' => $server->id, 'permissions' => ['file.read-content']]);
    auth()->setUser($sub->fresh());
    ZomboidConfigManager\Support\Access::class;

    assertTrue(PzModsPage::canAccess(), 'read-only subuser can open the page');
    freshRequest();
    Livewire::mount(PzModsPage::class);
    $t = Livewire::test(ServerModsTable::class, ['save' => $save]);
    $widget = $t->instance();
    $can = (fn () => $this->canWrite())->call($widget);
    assertTrue($can === false, 'canWrite false');
    $apply = $widget->getTable()->getAction('apply');
    assertTrue($apply !== null && ! $apply->isVisible(), 'apply hidden');
    $refused = false;
    try {
        $t->call('mountTableAction', 'apply');
        $t->call('callMountedTableAction');
        $refused = $t->instance()->getMountedTableAction() === null;
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        $refused = $e->getStatusCode() === 403;
    }
    $refused = $refused && ! in_array('.cache/Server/' . $save . '.ini', $files->writes, true);
    assertTrue($refused, 'apply refused');
    $direct = false;
    try {
        (fn () => $this->applyToServer())->call($widget);
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        $direct = $e->getStatusCode() === 403;
    }
    assertTrue($direct, 'apply refused server-side');
    $updateNow = $widget->getTable()->getAction('update_mods_now');
    assertTrue($updateNow !== null && ! $updateNow->isVisible(), 'update mods now hidden');
    // file permissions but no control.restart: may edit the mod list, may not schedule restarts (finding 5)
    DB::table('subusers')->where('user_id', $sub->id)->update(['permissions' => json_encode(['file.read-content', 'file.create', 'file.update'])]);
    auth()->setUser($sub->fresh());
    freshRequest();
    $p = Livewire::test(PzModsPage::class)->set('activeTab', 'updates');
    $page = $p->instance();
    assertTrue((fn () => $this->canChangeUpdates())->call($page) === false, 'update settings and clear hidden without control.restart');
    assertTrue((fn () => $this->canCheckNow())->call($page) === true, 'check now allowed with file permissions');
    $refused = false;
    try {
        (fn () => $this->saveUpdateSettings(['game_auto' => true, 'warn_minutes' => 5, 'check_minutes' => 5]))->call($page);
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        $refused = $e->getStatusCode() === 403;
    }
    assertTrue($refused, 'game_auto refused server-side without control.restart');

    // read-only: cannot even run "Check now"
    DB::table('subusers')->where('user_id', $sub->id)->update(['permissions' => json_encode(['file.read-content'])]);
    auth()->setUser($sub->fresh());
    freshRequest();
    $page = Livewire::test(PzModsPage::class)->set('activeTab', 'updates')->instance();
    assertTrue((fn () => $this->canCheckNow())->call($page) === false, 'check now hidden for read-only');
} finally {
    DB::rollBack();
    auth()->setUser($root);
}
assertTrue(count($files->writes) === $writesAfterImport, 'subuser wrote nothing');

// node stops answering: the tables say so and refuse every change (review finding 1)
freshRequest();
$files->failReads = true;
$writesBefore = count($files->writes);
$t = Livewire::test(ServerModsTable::class, ['save' => $save]);
assertTrue(str_contains((string) $t->html(), 'could not be read'), 'unreadable list is shown as an error');
$blocked = false;
try {
    (fn () => $this->saveData(['mods' => [], 'extra_mod_ids' => []]))->call($t->instance());
} catch (Throwable) {
    $blocked = true;
}
assertTrue($blocked && count($files->writes) === $writesBefore, 'no save while the list is unreadable');
$files->failReads = false;

echo "All RenderModsTest assertions passed.\n";
