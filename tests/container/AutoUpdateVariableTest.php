<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use App\Models\EggVariable;
use App\Models\User;
use ZomboidConfigManager\Filament\Server\Pages\PzModsPage;

// Who may switch AUTO_UPDATE on from the Mods page: root admins always; the owner only when the egg lets
// users edit the variable; nobody when the egg's rules would reject "1". In-memory models, no DB writes.
$server = fakeServer();
$owner = new User();
$owner->id = 990077;
$server->owner_id = $owner->id;
$stranger = new User();
$stranger->id = 990078;
$root = User::all()->first(fn (User $u) => $u->isRootAdmin());

$var = fn (bool $editable, string $rules = 'required|boolean') => tap(new EggVariable(), function ($v) use ($editable, $rules) {
    $v->env_variable = 'AUTO_UPDATE';
    $v->user_editable = $editable;
    $v->user_viewable = true;
    $v->rules = $rules;
});

assertTrue(PzModsPage::mayEnableAutoUpdate($owner, $server, $var(true)) === true, 'owner, editable');
assertTrue(PzModsPage::mayEnableAutoUpdate($owner, $server, $var(false)) === false, 'owner, locked by admin');
assertTrue(PzModsPage::mayEnableAutoUpdate($stranger, $server, $var(true)) === false, 'not the owner');
assertTrue(PzModsPage::mayEnableAutoUpdate($root, $server, $var(false)) === true, 'root admin, locked');
assertTrue(PzModsPage::mayEnableAutoUpdate($root, $server, $var(true, 'required|in:yes,no')) === false, 'rules reject 1');
assertTrue(PzModsPage::mayEnableAutoUpdate($owner, $server, null) === false, 'no variable');

echo "All AutoUpdateVariableTest assertions passed.\n";
