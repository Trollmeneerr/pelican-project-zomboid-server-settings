<?php

namespace ZomboidConfigManager\Updates;

use App\Models\Server;

/** What the restart flow needs from the game server. Swapped for a fake in tests, so they never touch Wings. */
interface ServerConsole
{
    public function send(Server $server, string $command): void;

    public function restart(Server $server): void;

    /** Players online, or null when that could not be found out. */
    public function players(Server $server): ?int;

    public function isRunning(Server $server): bool;
}
