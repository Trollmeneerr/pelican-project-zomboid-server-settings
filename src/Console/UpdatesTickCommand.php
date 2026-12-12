<?php

namespace ZomboidConfigManager\Console;

use App\Models\Server;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;
use ZomboidConfigManager\Support\Access;
use ZomboidConfigManager\Updates\Notifier;
use ZomboidConfigManager\Updates\RestartFlow;
use ZomboidConfigManager\Updates\ServerConsole;
use ZomboidConfigManager\Updates\UpdateState;

/** Advances every Project Zomboid server's update flow by one step. Scheduled once a minute. */
class UpdatesTickCommand extends Command
{
    protected $signature = 'zomboid-config-manager:updates-tick {--server= : Only this server id} {--dry-run : Print what would happen; send, restart and notify nothing}';

    protected $description = 'Checks Project Zomboid servers for game and mod updates and runs pending update restarts';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        if ($dry) {
            $this->bindDryRun();
        }

        $query = Server::query()->with(['egg', 'variables', 'node', 'user']);
        if ($this->option('server')) {
            $query->whereKey((int) $this->option('server'));
        }

        foreach ($query->get() as $server) {
            if (! Access::isZomboidServer($server) || $server->isInConflictState()) {
                continue;
            }
            try {
                app(RestartFlow::class)->tick($server);
                if ($dry) {
                    $st = app(UpdateState::class)->read($server);
                    $this->line("#{$server->id} {$server->name}: phase {$st['run']['phase']}; " . ($st['last_check']['note'] ?? 'not checked (not due)'));
                }
            } catch (Throwable $e) {
                Log::error('zomboid-config-manager: update tick failed', ['server' => $server->id, 'error' => $e->getMessage()]);
                if ($dry) {
                    $this->error("#{$server->id}: {$e->getMessage()}");
                }
            }
        }

        return self::SUCCESS;
    }

    /** Console and notifications are recorded and printed; state goes to a throwaway copy. */
    private function bindDryRun(): void
    {
        $command = $this;
        $real = storage_path('app/zomboid-config-manager/updates');
        $tmp = sys_get_temp_dir() . '/zcm-dry-' . getmypid();
        @mkdir($tmp, 0700, true);
        foreach (glob($real . '/server-*.json') ?: [] as $file) {
            copy($file, $tmp . '/' . basename($file));
        }
        app()->instance(UpdateState::class, new UpdateState($tmp));

        app()->instance(ServerConsole::class, new class($command) implements ServerConsole
        {
            public function __construct(private Command $out) {}

            public function send(Server $server, string $command): void
            {
                $this->out->line("  [dry] #{$server->id} console: {$command}");
            }

            public function restart(Server $server): void
            {
                $this->out->line("  [dry] #{$server->id} restart");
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

        app()->instance(Notifier::class, new class($command) extends Notifier
        {
            public function __construct(private Command $out) {}

            public function send(Server $server, string $title, string $body, string $status = 'info'): void
            {
                $this->out->line("  [dry] #{$server->id} notify {$this->recipients($server)->count()} user(s): {$title}");
            }
        });
    }
}
