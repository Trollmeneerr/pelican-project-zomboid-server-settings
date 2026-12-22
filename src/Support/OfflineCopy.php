<?php

namespace ZomboidConfigManager\Support;

use App\Models\Server;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What the panel keeps for one plugin so its pages work while a server's machine is unreachable: the last seen copy
 * of each settings file, and the changes waiting to be sent. One file per server, encrypted with the panel's key
 * because settings files can hold passwords.
 *
 * A waiting change is ['base' => ?string, 'known' => bool, 'mine' => ?string, 'by' => ?int, 'at' => int,
 * 'clash' => ?array, 'error' => ?string, 'prefer' => ?string]. "base" is the server's file as it was when the change
 * was made (null = no such file; known = false when nobody looked), "mine" is the file wanted (null = delete it).
 */
final class OfflineCopy
{
    /**
     * How long a machine counts as down after it did not answer. The background run asks again every minute and either
     * extends or clears this, so pages never wait for a dead machine (which can take 15 seconds to time out).
     */
    private const DOWN_SECONDS = 180;

    private const EMPTY = ['files' => [], 'dirs' => [], 'waiting' => [], 'refreshed' => 0];

    /** @var array<string, array> */
    private array $state = [];

    /** @var array<string, array{files: array, dirs: array}> seen this request, stored in one go at the end */
    private array $seen = [];

    public function __construct(private string $plugin, private ?string $base = null)
    {
        app()->terminating(fn () => $this->flush());
    }

    public function enabled(): bool
    {
        return (bool) config($this->plugin . '.offline_copy', false);
    }

    /** Must survive a recreated panel container: in Pelican's Docker image only /pelican-data does. */
    private function folder(): string
    {
        return $this->base ??= is_writable('/pelican-data')
            ? '/pelican-data/' . $this->plugin . '/offline'
            : storage_path('app/' . $this->plugin . '/offline');
    }

    /* ------------------------------------------------------------------ is the machine reachable */

    public function isDown(Server $server): bool
    {
        return $this->enabled() && Cache::has($this->downKey($server));
    }

    public function markDown(Server $server): void
    {
        if ($this->enabled()) {
            Cache::put($this->downKey($server), true, self::DOWN_SECONDS);
        }
    }

    public function clearDown(Server $server): void
    {
        Cache::forget($this->downKey($server));
    }

    private function downKey(Server $server): string
    {
        return $this->plugin . ':node-down:' . $server->node_id;
    }

    /* ------------------------------------------------------------------ copies */

    /** @return array{content: ?string, at: int}|null null when there is no copy; content null = the file did not exist */
    public function file(Server $server, string $path): ?array
    {
        return $this->seen[$server->uuid]['files'][$path] ?? $this->load($server->uuid)['files'][$path] ?? null;
    }

    /** @return array{list: array, at: int}|null */
    public function dir(Server $server, string $dir): ?array
    {
        return $this->seen[$server->uuid]['dirs'][$dir] ?? $this->load($server->uuid)['dirs'][$dir] ?? null;
    }

    public function remember(Server $server, string $path, ?string $content): void
    {
        if ($this->enabled()) {
            $this->seen[$server->uuid]['files'][$path] = ['content' => $content, 'at' => time()];
        }
    }

    public function rememberDir(Server $server, string $dir, array $list): void
    {
        if ($this->enabled()) {
            $this->seen[$server->uuid]['dirs'][$dir] = ['list' => $list, 'at' => time()];
        }
    }

    public function flush(): void
    {
        foreach ($this->seen as $uuid => $seen) {
            unset($this->seen[$uuid]);
            $old = $this->load($uuid);
            $new = false;
            foreach (['files' => 'content', 'dirs' => 'list'] as $kind => $field) {
                foreach ($seen[$kind] ?? [] as $key => $entry) {
                    $had = $old[$kind][$key] ?? null;
                    $new = $new || $had === null || $had[$field] !== $entry[$field] || $entry['at'] - $had['at'] > 60;
                }
            }
            if (! $new) {
                continue;
            }
            try {
                $this->change($uuid, function (array $s) use ($seen): array {
                    foreach (['files', 'dirs'] as $kind) {
                        $s[$kind] = array_replace($s[$kind], $seen[$kind] ?? []);
                    }

                    return $s;
                });
            } catch (Throwable $e) {
                Log::warning($this->plugin . ': the offline copy was not updated', ['error' => $e->getMessage()]);
            }
        }
    }

    public function refreshedAt(Server $server): int
    {
        return (int) $this->load($server->uuid)['refreshed'];
    }

    /** Called after a full refresh: also drops copies of files that are gone. */
    public function markRefreshed(Server $server, array $paths): void
    {
        $this->flush();
        $this->change($server->uuid, function (array $s) use ($paths): array {
            $s['files'] = array_intersect_key($s['files'], array_flip($paths));
            $s['refreshed'] = time();

            return $s;
        });
    }

    /* ------------------------------------------------------------------ waiting changes */

    /** @return array<string, array> path => change */
    public function waiting(Server $server): array
    {
        return $this->load($server->uuid)['waiting'];
    }

    /** Puts a file (null = delete it) on the waiting list. Putting it back as it was takes it off again. */
    public function queue(Server $server, string $path, ?string $mine, ?int $by): void
    {
        $copy = $this->file($server, $path);
        $this->changeWaiting($server, function (array $waiting) use ($path, $mine, $by, $copy): array {
            $entry = $waiting[$path] ?? ['base' => $copy['content'] ?? null, 'known' => $copy !== null];
            if ($entry['known'] && $entry['base'] === $mine) {
                unset($waiting[$path]);

                return $waiting;
            }
            if (array_key_exists('mine', $entry) && $entry['mine'] === $mine) {
                return $waiting;
            }
            $waiting[$path] = ['base' => $entry['base'], 'known' => $entry['known'], 'mine' => $mine, 'by' => $by, 'at' => time(), 'clash' => null, 'error' => null, 'prefer' => null];

            return $waiting;
        });
    }

    /** @param  Closure(array<string, array>): array<string, array>  $change */
    public function changeWaiting(Server $server, Closure $change): void
    {
        $this->change($server->uuid, function (array $s) use ($change): array {
            $s['waiting'] = $change($s['waiting']);

            return $s;
        });
    }

    /** @return list<string> uuids of servers with something stored */
    public function uuids(): array
    {
        return array_map(fn ($f) => basename($f, '.bin'), glob($this->folder() . '/*.bin') ?: []);
    }

    /** Number of servers with changes that were not sent yet. */
    public function serversWaiting(): int
    {
        return count(array_filter($this->uuids(), fn ($uuid) => $this->load($uuid)['waiting'] !== []));
    }

    public function forget(string $uuid): void
    {
        @unlink($this->storedAt($uuid));
        @unlink($this->storedAt($uuid) . '.lock');
        unset($this->state[$uuid], $this->seen[$uuid]);
    }

    /** One sync per server at a time. Returns null when another one is still busy. */
    public function exclusively(Server $server, Closure $do): mixed
    {
        $lock = Cache::lock($this->plugin . ':offline-sync:' . $server->uuid, 300);
        if (! $lock->get()) {
            return null;
        }
        try {
            return $do();
        } finally {
            $lock->release();
        }
    }

    /* ------------------------------------------------------------------ storage */

    private function storedAt(string $uuid): string
    {
        return $this->folder() . '/' . preg_replace('/[^A-Za-z0-9-]/', '', $uuid) . '.bin';
    }

    private function load(string $uuid): array
    {
        return $this->state[$uuid] ??= $this->read($uuid);
    }

    private function read(string $uuid): array
    {
        $file = $this->storedAt($uuid);
        if (! is_file($file)) {
            return self::EMPTY;
        }
        try {
            $data = unserialize(Crypt::decryptString((string) file_get_contents($file)), ['allowed_classes' => false]);
        } catch (Throwable $e) {
            // Most likely a new APP_KEY. Set aside, not deleted: it may hold changes that were never sent.
            Log::error($this->plugin . ': the offline copy could not be opened and was set aside', ['file' => $file, 'error' => $e->getMessage()]);
            @rename($file, $file . '.unreadable');

            return self::EMPTY;
        }

        return is_array($data) ? array_replace(self::EMPTY, $data) : self::EMPTY;
    }

    /** Reads, changes and writes a server's file under a lock, so two requests cannot undo each other. */
    private function change(string $uuid, Closure $change): void
    {
        $folder = $this->folder();
        if (! is_dir($folder) && ! @mkdir($folder, 0700, true) && ! is_dir($folder)) {
            throw new \RuntimeException("The panel cannot write to {$folder}, so nothing was saved.");
        }
        $file = $this->storedAt($uuid);
        $lock = @fopen($file . '.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new \RuntimeException("The panel cannot write to {$folder}, so nothing was saved.");
        }
        try {
            $new = $change($this->read($uuid));
            $tmp = $file . '.tmp';
            $bytes = Crypt::encryptString(serialize($new));
            if (@file_put_contents($tmp, $bytes) !== strlen($bytes) || ! @chmod($tmp, 0600) || ! @rename($tmp, $file)) {
                throw new \RuntimeException('The panel could not store the change (is its disk full?), so nothing was saved.');
            }
            $this->state[$uuid] = $new;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
