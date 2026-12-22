<?php

namespace ZomboidConfigManager\Console;

use App\Models\Server;
use Illuminate\Console\Command;
use ZomboidConfigManager\Services\SpawnService;
use ZomboidConfigManager\Support\Access;
use ZomboidConfigManager\Support\OfflineCopy;
use ZomboidConfigManager\Support\OfflineTick;
use ZomboidConfigManager\Support\ServerFiles;
use ZomboidConfigManager\Workshop\ModList;

/** Sends changes that waited for an offline server, and keeps the copies fresh. Scheduled once a minute. */
class OfflineTickCommand extends Command
{
    private const MAX_FILE = 2 * 1024 * 1024;

    protected $signature = 'zomboid-config-manager:offline-tick';

    protected $description = 'Sends settings that waited for an offline Project Zomboid server and refreshes the offline copies';

    public static function hasWork(): bool
    {
        $copy = app(OfflineCopy::class);

        return $copy->enabled() || $copy->uuids() !== [];
    }

    public function handle(OfflineTick $tick): int
    {
        $tick->tidy();
        $servers = Server::query()->with(['egg', 'node'])->get()->filter(fn (Server $s) => Access::isZomboidServer($s));
        foreach ($tick->run($servers, $this->refresh(...), 'Restart the server to apply them.') as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function refresh(Server $server): array
    {
        $files = app(ServerFiles::class);
        $dir = $files->configDir($server);
        $entries = $files->tryList($server, $dir);
        if ($entries === null) {
            return []; // not a reason to throw away the copies there are
        }
        $paths = [ModList::FILE, app(SpawnService::class)->sharedJsonPath($server)];
        foreach ($entries as $entry) {
            if ($entry['file'] && $entry['size'] <= self::MAX_FILE && ServerFiles::isSettingsFile("{$dir}/{$entry['name']}")) {
                $paths[] = "{$dir}/{$entry['name']}";
            }
        }
        $files->readMany($server, $paths);

        return $paths;
    }
}
