<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use App\Models\Server;
use ZomboidConfigManager\Updates\Notifier;
use ZomboidConfigManager\Updates\RestartFlow;
use ZomboidConfigManager\Updates\ServerConsole;
use ZomboidConfigManager\Updates\UpdateChecker;
use ZomboidConfigManager\Updates\UpdateState;

class FakeConsole implements ServerConsole
{
    public array $commands = [];

    public int $restarts = 0;

    public ?int $players = 3;

    public bool $running = true;

    public bool $sendFails = false;

    public bool $restartFails = false;

    public function send(Server $server, string $command): void
    {
        if ($this->sendFails) {
            throw new RuntimeException('server is offline');
        }
        $this->commands[] = $command;
    }

    public function restart(Server $server): void
    {
        if ($this->restartFails) {
            throw new RuntimeException('node refused');
        }
        $this->restarts++;
    }

    public function players(Server $server): ?int
    {
        return $this->players;
    }

    public function isRunning(Server $server): bool
    {
        return $this->running;
    }
}

class FakeChecker extends UpdateChecker
{
    public array $result;

    public function __construct()
    {
        $this->result = self::blank();
    }

    public static function blank(): array
    {
        return ['game' => ['outdated' => false, 'installed' => 100, 'latest' => 100], 'mods' => [], 'missing' => [], 'acf' => ['11' => 1000], 'degraded' => false, 'note' => 'Everything up to date.'];
    }

    public int $calls = 0;

    public function check(Server $server, bool $fresh = false): array
    {
        $this->calls++;

        return $this->result;
    }
}

class FakeNotifier extends Notifier
{
    public array $sent = [];

    public function __construct() {}

    public function send(Server $server, string $title, string $body, string $status = 'info'): void
    {
        $this->sent[] = $title;
    }
}

/** A fresh flow on a temp state dir with a fake clock. */
function flow(&$t, ?FakeConsole &$console, ?FakeChecker &$checker, ?FakeNotifier &$notifier, bool $gameAuto = true): array
{
    $dir = sys_get_temp_dir() . '/zcm-flow-' . bin2hex(random_bytes(4));
    $state = new UpdateState($dir);
    $console = new FakeConsole();
    $checker = new FakeChecker();
    $notifier = new FakeNotifier();
    $t = 1_000_000;
    $server = fakeServer();
    $av = new stdClass();
    $av->env_variable = 'AUTO_UPDATE';
    $av->server_value = '1';
    $av->default_value = '0';
    $server->setRelation('variables', $server->variables->push($av));
    $st = $state->read($server);
    $st['settings']['game_auto'] = $gameAuto;
    $state->write($server, $st);
    $flow = new RestartFlow($state, $checker, $console, $notifier, function () use (&$t) { return $t; }, function () {});

    return [$flow, $state, $server];
}

$countOf = fn (array $cmds, string $needle) => count(array_filter($cmds, fn ($c) => str_contains($c, $needle)));

// 1. game outdated, 3 players: warn 5 min, 1 min, countdown, save, restart, verifying
[$flow, $state, $server] = flow($t, $console, $checker, $notifier);
$checker->result['game'] = ['outdated' => true, 'installed' => 100, 'latest' => 101];
$flow->tick($server);
assertTrue($state->read($server)['run']['phase'] === 'warning', '1: warning');
assertTrue(in_array('servermsg "Server restarting in 5 minutes for a game update"', $console->commands, true), '1: first warning ' . json_encode($console->commands));
$t += 240; $flow->tick($server);
assertTrue($countOf($console->commands, 'Server restarting in 1 minute') === 1, '1: one-minute warning');
$t += 60; $flow->tick($server);
assertTrue($countOf($console->commands, 'Restarting in ') === 10 && in_array('save', $console->commands, true) && $console->restarts === 1, '1: countdown, save, restart');
assertTrue($state->read($server)['run']['phase'] === 'verifying', '1: verifying');

// 3. verify success: build changed -> idle, welcome back, game_auto still on
$checker->result['game'] = ['outdated' => false, 'installed' => 101, 'latest' => 101];
$t += 480; $flow->tick($server);
$st = $state->read($server);
assertTrue($st['run']['phase'] === 'idle' && $st['settings']['game_auto'] === true, '3: back to idle');
assertTrue(in_array('servermsg "Update installed, welcome back"', $console->commands, true), '3: welcome back');

// 10. another game update within 30 min of the restart -> no new restart
$checker->result['game'] = ['outdated' => true, 'installed' => 101, 'latest' => 102];
$t += 600; $flow->tick($server);
assertTrue($console->restarts === 1 && $state->read($server)['run']['phase'] === 'idle', '10: minimum gap');

// 2. nobody online -> restart on the first tick, no warnings
[$flow, $state, $server] = flow($t, $console, $checker, $notifier);
$console->players = 0;
$checker->result['game'] = ['outdated' => true, 'installed' => 100, 'latest' => 101];
$flow->tick($server);
assertTrue($console->restarts === 1 && $countOf($console->commands, 'servermsg') === 0, '2: immediate restart without messages');

// 4. verify failure: build unchanged -> failed, game_auto off, one notification, never again
[$flow, $state, $server] = flow($t, $console, $checker, $notifier);
$console->players = 0;
$checker->result['game'] = ['outdated' => true, 'installed' => 100, 'latest' => 101];
$flow->tick($server);
$t += 480; $flow->tick($server);
$st = $state->read($server);
assertTrue($st['run']['phase'] === 'failed' && $st['settings']['game_auto'] === false && count($notifier->sent) === 1, '4: failed and switched off');
$t += 60; $flow->tick($server);
$t += 3600; $flow->tick($server);
assertTrue($console->restarts === 1 && count($notifier->sent) === 1, '4: no loop');

// 5. server never comes back -> failed after the 30 min deadline
[$flow, $state, $server] = flow($t, $console, $checker, $notifier);
$console->players = 0;
$checker->result['game'] = ['outdated' => true, 'installed' => 100, 'latest' => 101];
$flow->tick($server);
$console->running = false;
$t += 600; $flow->tick($server);
assertTrue($state->read($server)['run']['phase'] === 'verifying', '5: still waiting');
$t += 1260; $flow->tick($server);
assertTrue($state->read($server)['run']['phase'] === 'failed' && count($notifier->sent) === 1, '5: failed after deadline');

// 6. degraded check, game unknown -> nothing happens
[$flow, $state, $server] = flow($t, $console, $checker, $notifier);
$checker->result['game'] = ['outdated' => false, 'installed' => 100, 'latest' => null];
$checker->result['degraded'] = true;
$flow->tick($server);
assertTrue($console->restarts === 0 && $notifier->sent === [] && $state->read($server)['run']['phase'] === 'idle', '6: unknown is not an update');

// 7. same outdated mods over 5 checks -> one notification; a newer steam time -> a second
[$flow, $state, $server] = flow($t, $console, $checker, $notifier, false);
$checker->result['mods'] = [['id' => '11', 'title' => 'Eleven', 'acf' => 1000, 'steam' => 2000]];
for ($i = 0; $i < 5; $i++) {
    $flow->tick($server);
    $t += 301;
}
assertTrue(count($notifier->sent) === 1 && str_contains($notifier->sent[0], '1 mod update'), '7: one notification ' . json_encode($notifier->sent));
$checker->result['mods'][0]['steam'] = 3000;
$flow->tick($server);
assertTrue(count($notifier->sent) === 2, '7: new update, new notification');
$t += 30; $flow->tick($server);
assertTrue(count($notifier->sent) === 2, '7: checks wait for check_minutes');

// 8. game_auto off, game outdated -> no restart, mod notices still work
[$flow, $state, $server] = flow($t, $console, $checker, $notifier, false);
$checker->result['game'] = ['outdated' => true, 'installed' => 100, 'latest' => 101];
$checker->result['mods'] = [['id' => '11', 'title' => 'Eleven', 'acf' => 1000, 'steam' => 2000]];
$flow->tick($server);
assertTrue($console->restarts === 0 && count($notifier->sent) === 1, '8: notices without restarts');

// 9. update mods now: warning with reason mod; success when the acf time moved
[$flow, $state, $server] = flow($t, $console, $checker, $notifier, false);
$checker->result['mods'] = [['id' => '11', 'title' => 'Eleven', 'acf' => 1000, 'steam' => 2000]];
$flow->updateModsNow($server, 'tester');
$st = $state->read($server);
assertTrue($st['run']['phase'] === 'warning' && $st['run']['reason'] === 'mod', '9: warning for mods');
try {
    $flow->updateModsNow($server, 'tester');
    assertTrue(false, '9: second press must be refused while running');
} catch (RuntimeException) {
}
$t += 300; $flow->tick($server);
assertTrue($console->restarts === 1, '9: restarted');
$checker->result['acf'] = ['11' => 2000];
$checker->result['mods'] = [];
$t += 480; $flow->tick($server);
assertTrue($state->read($server)['run']['phase'] === 'idle', '9: verified');

// 9b. update mods now, acf unchanged -> failed, notified, game_auto untouched
[$flow, $state, $server] = flow($t, $console, $checker, $notifier, true);
$console->players = 0;
$checker->result['mods'] = [['id' => '11', 'title' => 'Eleven', 'acf' => 1000, 'steam' => 2000]];
$flow->updateModsNow($server, 'tester');
$t += 480; $flow->tick($server);
$st = $state->read($server);
assertTrue($st['run']['phase'] === 'failed' && $st['settings']['game_auto'] === true && count($notifier->sent) === 1, '9b: manual failure keeps game_auto');

// AUTO_UPDATE off -> refused
[$flow, $state, $server] = flow($t, $console, $checker, $notifier);
$server->variables->last()->server_value = '0';
try {
    $flow->updateModsNow($server, 'tester');
    assertTrue(false, 'AUTO_UPDATE=0 must refuse');
} catch (RuntimeException) {
}
assertTrue(! RestartFlow::autoUpdateVariableOk($server), 'AUTO_UPDATE detection');

// settings are clamped on read
$st = $state->read($server);
$st['settings']['warn_minutes'] = 999;
$st['settings']['check_minutes'] = 0;
$state->write($server, $st);
$st = $state->read($server);
assertTrue($st['settings']['warn_minutes'] === 30 && $st['settings']['check_minutes'] === 1, 'clamped');

// 11. a held lock (the panel is changing this server's state) makes the tick skip, and the panel waits its turn
[$flow, $state, $server] = flow($t, $console, $checker, $notifier);
$checker->result['game'] = ['outdated' => true, 'installed' => 100, 'latest' => 101];
$lock = Illuminate\Support\Facades\Cache::lock(UpdateState::lockKey($server), 120);
assertTrue($lock->get(), 'test holds the lock');
$flow->tick($server);
assertTrue($console->commands === [] && $console->restarts === 0 && $state->read($server)['run']['phase'] === 'idle', '11: tick skipped while locked');
$state->lockWait = 1;
$busy = false;
try {
    $flow->updateModsNow($server, 'tester');
} catch (RuntimeException $e) {
    $busy = str_contains($e->getMessage(), 'busy');
}
assertTrue($busy, '11: panel action reports busy');
$lock->release();
$flow->tick($server);
assertTrue($state->read($server)['run']['phase'] === 'warning', '11: next tick runs normally');

// 12. server stopped: no warning, no restart, and the next check waits its turn (finding 6)
[$flow, $state, $server] = flow($t, $console, $checker, $notifier);
$checker->result['game'] = ['outdated' => true, 'installed' => 100, 'latest' => 101];
$console->running = false;
$flow->tick($server);
assertTrue($console->commands === [] && $console->restarts === 0 && $state->read($server)['run']['phase'] === 'idle', '12: stopped server is left alone');
$t += 60; $flow->tick($server);
assertTrue($checker->calls === 1, '12: check time was saved');

// 13. console sends fail during the warning: no exception, state saved, restart still happens
[$flow, $state, $server] = flow($t, $console, $checker, $notifier);
$checker->result['game'] = ['outdated' => true, 'installed' => 100, 'latest' => 101];
$console->sendFails = true;
$flow->tick($server);
assertTrue($state->read($server)['run']['phase'] === 'warning', '13: warning saved although the message failed');
$t += 300; $flow->tick($server);
assertTrue($console->restarts === 1 && $state->read($server)['run']['phase'] === 'verifying', '13: restarted');

// 14. server stopped during the warning: the warning is called off
[$flow, $state, $server] = flow($t, $console, $checker, $notifier);
$checker->result['game'] = ['outdated' => true, 'installed' => 100, 'latest' => 101];
$flow->tick($server);
$console->running = false;
$t += 300; $flow->tick($server);
assertTrue($console->restarts === 0 && $state->read($server)['run']['phase'] === 'idle', '14: stopped during warning, no restart');

// 15. the node refuses the restart: failed, one notification, no loop
[$flow, $state, $server] = flow($t, $console, $checker, $notifier);
$console->players = 0;
$console->restartFails = true;
$checker->result['game'] = ['outdated' => true, 'installed' => 100, 'latest' => 101];
$flow->tick($server);
$t += 60; $flow->tick($server);
assertTrue($state->read($server)['run']['phase'] === 'failed' && count($notifier->sent) === 1, '15: refused restart fails once');

echo "All RestartFlowTest assertions passed.\n";
