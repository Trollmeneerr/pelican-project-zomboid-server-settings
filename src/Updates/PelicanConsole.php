<?php

namespace ZomboidConfigManager\Updates;

use App\Models\Server;
use App\Repositories\Daemon\DaemonServerRepository;
use Throwable;
use ZomboidConfigManager\Support\ServerFiles;

/** ServerConsole through Wings: console commands, the power action, and the server's own log. */
class PelicanConsole implements ServerConsole
{
    public function __construct(private ServerFiles $files, private DaemonServerRepository $daemon) {}

    public function send(Server $server, string $command): void
    {
        $server->send($command);
    }

    public function restart(Server $server): void
    {
        $this->daemon->setServer($server)->power('restart');
    }

    /** Sends "players" and reads "Players connected (N)" that the server writes to its newest DebugLog. */
    public function players(Server $server): ?int
    {
        try {
            $dir = ServerFiles::besideConfigDir($this->files->configDir($server), 'Logs');
            $log = $this->newestLog($server, $dir);
            if ($log === null) {
                return null;
            }
            $offset = strlen($this->files->read($server, "{$dir}/{$log}"));
            $server->send('players');
            for ($i = 0; $i < 6; $i++) {
                sleep(1);
                $tail = substr($this->files->read($server, "{$dir}/{$log}"), $offset);
                if (preg_match('/Players connected \((\d+)\)/', $tail, $m)) {
                    return (int) $m[1];
                }
            }
        } catch (Throwable) {
        }

        return null;
    }

    public function isRunning(Server $server): bool
    {
        try {
            $details = $this->daemon->setServer($server)->getDetailsIfAnswered(5);
        } catch (Throwable) {
            return false;
        }

        return ($details['state'] ?? null) === 'running';
    }

    private function newestLog(Server $server, string $dir): ?string
    {
        $names = array_column($this->files->list($server, $dir, true), 'name');
        $logs = array_values(array_filter($names, fn ($n) => is_string($n) && str_ends_with($n, 'DebugLog-server.txt')));
        rsort($logs);

        return $logs[0] ?? null;
    }
}
