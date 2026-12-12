<?php

namespace ZomboidConfigManager\Updates;

use App\Models\Server;
use Closure;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * One server's update cycle, advanced once a minute by the scheduler:
 *
 *   idle ──(game update + game_auto, or "Update mods now")──> warning ──(time up)──> verifying ──> idle
 *                                                                                         └──> failed
 *
 * Rules: never restart on unknown information, never restart automatically twice within 30 minutes, and
 * after a restart that did not install the update stop for good (failed, game auto-update switched off,
 * one notification) instead of trying again.
 */
class RestartFlow
{
    public const COUNTDOWN_SECONDS = 10;

    public const VERIFY_GRACE = 480;

    public const VERIFY_DEADLINE = 1800;

    public const MIN_GAP = 1800;

    private Closure $now;

    private Closure $sleep;

    public function __construct(
        private UpdateState $state,
        private UpdateChecker $checker,
        private ServerConsole $console,
        private Notifier $notifier,
        ?Closure $now = null,
        ?Closure $sleep = null,
    ) {
        $this->now = $now ?? fn (): int => time();
        $this->sleep = $sleep ?? function (int $seconds): void {
            sleep($seconds);
        };
    }

    /** True only when the egg's AUTO_UPDATE variable is 1: otherwise a restart would not download anything. */
    public static function autoUpdateVariableOk(Server $server): bool
    {
        foreach ($server->variables ?? [] as $variable) {
            if (($variable->env_variable ?? '') === 'AUTO_UPDATE') {
                return trim((string) ($variable->server_value ?? $variable->default_value ?? '')) === '1';
            }
        }

        return false;
    }

    public function tick(Server $server): void
    {
        // Skip this minute when the panel is changing this server's state; the next tick picks it up.
        $this->state->locked($server, fn () => $this->tickLocked($server), wait: false);
    }

    private function tickLocked(Server $server): void
    {
        $st = $this->state->read($server);
        $st = match ($st['run']['phase'] ?? 'idle') {
            'warning' => $this->whileWarning($server, $st),
            'verifying' => $this->whileVerifying($server, $st),
            'failed' => $st,
            default => $this->whileIdle($server, $st),
        };
        $this->state->write($server, $st);
    }

    /** "Update mods now": warns players, restarts so SteamCMD downloads the new versions, then checks they arrived. */
    public function updateModsNow(Server $server, string $by): string
    {
        return $this->state->locked($server, fn () => $this->updateModsNowLocked($server, $by));
    }

    private function updateModsNowLocked(Server $server, string $by): string
    {
        if (! self::autoUpdateVariableOk($server)) {
            throw new RuntimeException('Turn on the server\'s AUTO_UPDATE variable first: without it a restart does not download mod updates.');
        }
        $st = $this->state->read($server);
        if (in_array($st['run']['phase'] ?? 'idle', ['warning', 'verifying'], true)) {
            throw new RuntimeException('An update restart is already in progress.');
        }
        if (! $this->console->isRunning($server)) {
            throw new RuntimeException('The server is not running. Start it: with AUTO_UPDATE on it downloads mod updates while starting.');
        }

        $result = $this->checker->check($server, true);
        $stale = array_values(array_unique(array_merge(array_column($result['mods'], 'id'), $result['missing'])));
        if ($stale === []) {
            return $result['degraded'] ? 'Steam could not be checked right now, so nothing was restarted. Try again in a few minutes.' : 'All mods are already up to date.';
        }

        $st['last_check'] = $this->summary($result);
        $st = $this->startWarning($server, $st, 'mod', true, $by, [
            'stale_ids' => $stale,
            'acf_before' => $result['acf'] ?? [],
            'build_before' => $result['game']['installed'],
        ]);
        $this->state->write($server, $st);

        return $st['run']['phase'] === 'verifying'
            ? 'Nobody is online: the server is restarting now to download ' . count($stale) . ' mod update(s).'
            : 'Players have been warned. The server restarts in ' . $st['settings']['warn_minutes'] . ' minute(s) to download ' . count($stale) . ' mod update(s).';
    }

    /** Leaves the failed state (after someone looked into it). */
    public function acknowledge(Server $server): void
    {
        $this->state->mutate($server, function (array $st) {
            if (($st['run']['phase'] ?? 'idle') === 'failed') {
                $st['run'] = ['phase' => 'idle', 'next_check_at' => 0, 'last_restart_at' => $st['run']['last_restart_at'] ?? 0];
            }

            return $st;
        });
    }

    private function whileIdle(Server $server, array $st): array
    {
        $now = ($this->now)();
        if ($now < (int) ($st['run']['next_check_at'] ?? 0)) {
            return $st;
        }
        $st['run']['next_check_at'] = $now + $st['settings']['check_minutes'] * 60;
        // Saved first, so a failure further down cannot make every minute run a full check again.
        $this->state->write($server, $st);

        $result = $this->checker->check($server);
        $st['last_check'] = $this->summary($result);

        $fingerprint = Notifier::fingerprint($result['mods']);
        if ($fingerprint !== null && $fingerprint !== $st['notified']) {
            $titles = array_column(array_slice($result['mods'], 0, 10), 'title');
            $more = count($result['mods']) > 10 ? ' and ' . (count($result['mods']) - 10) . ' more' : '';
            $this->notifier->send($server, count($result['mods']) . ' mod update(s) available on ' . $server->name, implode(', ', $titles) . $more . '. Open Zomboid Mods and press "Update mods now" when it suits you.');
            $st['notified'] = $fingerprint;
        } elseif ($fingerprint === null && ! $result['degraded']) {
            $st['notified'] = null;
        }

        $game = $result['game'];
        $gameKnown = $game['installed'] !== null && $game['latest'] !== null;
        if ($st['settings']['game_auto'] && $game['outdated'] && $gameKnown
            && $now >= (int) ($st['run']['last_restart_at'] ?? 0) + self::MIN_GAP
            && self::autoUpdateVariableOk($server)
            && $this->console->isRunning($server)) {
            $st = $this->startWarning($server, $st, 'game', false, 'automatic', [
                'stale_ids' => [],
                'acf_before' => $result['acf'] ?? [],
                'build_before' => $game['installed'],
            ]);
        }

        return $st;
    }

    private function startWarning(Server $server, array $st, string $reason, bool $manual, string $by, array $extra): array
    {
        $now = ($this->now)();
        $minutes = $st['settings']['warn_minutes'];
        $st['run'] = array_merge([
            'phase' => 'warning',
            'reason' => $reason,
            'manual' => $manual,
            'by' => $by,
            'restart_at' => $now + $minutes * 60,
            'announced' => [],
            'last_restart_at' => $st['run']['last_restart_at'] ?? 0,
            'next_check_at' => 0,
        ], $extra);

        if ($this->console->players($server) === 0) {
            return $this->restartNow($server, $st, false);
        }

        $this->say($server, $minutes === 1 ? 'Server restarting in 1 minute' : "Server restarting in {$minutes} minutes for a {$reason} update");
        $st['run']['announced'][] = $minutes;

        return $st;
    }

    private function whileWarning(Server $server, array $st): array
    {
        $run = $st['run'];
        if (! $this->console->isRunning($server)) {
            // Stopped during the warning: nothing to restart, and it updates when it is started again.
            $st['run'] = ['phase' => 'idle', 'next_check_at' => 0, 'last_restart_at' => $run['last_restart_at'] ?? 0];

            return $st;
        }
        if (! $run['manual'] && ! $st['settings']['game_auto']) {
            // Game auto-update was switched off during the warning: call the automatic restart off.
            $st['run'] = ['phase' => 'idle', 'next_check_at' => 0, 'last_restart_at' => $run['last_restart_at'] ?? 0];

            return $st;
        }

        $remaining = (int) $run['restart_at'] - ($this->now)();
        if ($remaining <= 0) {
            return $this->restartNow($server, $st, true);
        }
        if ($remaining <= 60 && ! in_array(1, $run['announced'] ?? [], true)) {
            $this->say($server, 'Server restarting in 1 minute');
            $st['run']['announced'][] = 1;
        }

        return $st;
    }

    private function restartNow(Server $server, array $st, bool $countdown): array
    {
        if ($countdown) {
            for ($s = self::COUNTDOWN_SECONDS; $s >= 1; $s--) {
                $this->say($server, "Restarting in {$s}");
                ($this->sleep)(1);
            }
        }
        try {
            $this->console->send($server, 'save');
        } catch (Throwable $e) {
            Log::warning('zomboid-config-manager: save before update restart failed', ['server' => $server->id, 'error' => $e->getMessage()]);
        }
        ($this->sleep)(5);
        try {
            $this->console->restart($server);
        } catch (Throwable $e) {
            report($e);

            return $this->fail($server, $st, 'the node did not accept the restart command');
        }

        $now = ($this->now)();
        $st['run']['phase'] = 'verifying';
        $st['run']['restarted_at'] = $now;
        $st['run']['last_restart_at'] = $now;

        return $st;
    }

    private function whileVerifying(Server $server, array $st): array
    {
        $run = $st['run'];
        $elapsed = ($this->now)() - (int) $run['restarted_at'];
        if ($elapsed < self::VERIFY_GRACE) {
            return $st;
        }
        if (! $this->console->isRunning($server)) {
            return $elapsed >= self::VERIFY_DEADLINE ? $this->fail($server, $st, 'the server did not come back online within 30 minutes') : $st;
        }

        $result = $this->checker->check($server, true);
        $st['last_check'] = $this->summary($result);
        $verdict = $run['reason'] === 'game' ? $this->gameInstalled($run, $result) : $this->modsInstalled($run, $result);

        if ($verdict === true) {
            $this->say($server, 'Update installed, welcome back');
            $st['run'] = ['phase' => 'idle', 'next_check_at' => 0, 'last_restart_at' => $run['last_restart_at']];

            return $st;
        }
        if ($verdict === false) {
            return $this->fail($server, $st, 'the restart did not install the update');
        }

        // Unknown (the server or Steam did not answer): wait, but not past the deadline.
        return $elapsed >= self::VERIFY_DEADLINE ? $this->fail($server, $st, 'the update could not be confirmed within 30 minutes') : $st;
    }

    private function gameInstalled(array $run, array $result): ?bool
    {
        $installed = $result['game']['installed'];
        if ($installed === null) {
            return null;
        }

        return $installed !== $run['build_before'];
    }

    private function modsInstalled(array $run, array $result): ?bool
    {
        $acf = $result['acf'] ?? null;
        if (! is_array($acf)) {
            return null;
        }
        foreach ($run['stale_ids'] as $id) {
            $before = $run['acf_before'][$id] ?? null;
            if (! isset($acf[$id]) || ($before !== null && (int) $acf[$id] <= (int) $before)) {
                return false;
            }
        }

        return true;
    }

    private function fail(Server $server, array $st, string $why): array
    {
        $st['run']['phase'] = 'failed';
        $st['run']['failed_reason'] = $why;
        $what = $st['run']['reason'] === 'game' ? 'game update' : 'mod update';
        $extra = '';
        if (! $st['run']['manual']) {
            $st['settings']['game_auto'] = false;
            $extra = ' Automatic game updates are now off: switch them on again on the Zomboid Mods page once it is sorted.';
        }
        $this->notifier->send($server, "The {$what} on {$server->name} did not complete", "After the restart, {$why}. Nothing more will be restarted automatically.{$extra}", 'danger');

        return $st;
    }

    /** In-game message. A failure (server busy or just stopped) must not stop the update flow. */
    private function say(Server $server, string $text): void
    {
        try {
            $this->console->send($server, 'servermsg "' . str_replace('"', "'", $text) . '"');
        } catch (Throwable $e) {
            Log::warning('zomboid-config-manager: in-game message failed', ['server' => $server->id, 'error' => $e->getMessage()]);
        }
    }

    private function summary(array $result): array
    {
        return [
            'at' => ($this->now)(),
            'game' => $result['game'],
            'mods' => $result['mods'],
            'missing' => $result['missing'],
            'degraded' => $result['degraded'],
            'note' => $result['note'],
        ];
    }
}
