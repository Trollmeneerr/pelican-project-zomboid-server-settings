<?php

namespace ZomboidConfigManager\Support;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Closure;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Http\Client\ConnectionException;

/**
 * Game server files with a safety net. While the machine answers, this is a plain pass-through that keeps a copy of
 * the settings files. When it does not, reads come from that copy and writes go on the waiting list.
 * With the setting off, nothing is kept and nothing waits.
 */
class OfflineFiles
{
    /** @var array<string, bool> servers that answered during this request */
    private array $answered = [];

    /** @var array<string, bool> servers whose writes must go through the waiting list, see hold() */
    private array $held = [];

    /** @var array<string, int> oldest copy shown during this request */
    private array $served = [];

    /**
     * @param  Closure(string): bool  $keeps  settings files worth a copy
     * @param  Closure(string): bool  $keepsDir  folders whose listing is worth a copy
     * @param  Closure(string): bool  $waits  files that may wait for the server (includes everything $keeps accepts)
     */
    public function __construct(private OfflineCopy $copy, private Closure $keeps, private Closure $keepsDir, private Closure $waits, private ?int $maxBytes = null) {}

    public function repo(Server $server): DaemonFileRepository
    {
        return app(DaemonFileRepository::class)->setServer($server);
    }

    /** True when the machine does not answer (asked at most once per request). Always false with the setting off. */
    public function offline(Server $server): bool
    {
        if (! $this->copy->enabled()) {
            return false;
        }
        if ($this->copy->isDown($server)) {
            return true;
        }
        if (! isset($this->answered[$server->uuid])) {
            return ! $this->probe($server);
        }

        return false;
    }

    /** Asks the machine now, whatever was remembered about it. */
    public function probe(Server $server): bool
    {
        try {
            $this->repo($server)->getDirectory('/');
        } catch (ConnectionException) {
            $this->down($server);

            return false;
        } catch (\Throwable) {
            // It answered, if only to refuse.
        }
        $this->up($server);
        $this->copy->clearDown($server);

        return true;
    }

    /**
     * For a form that was filled from a copy: its changes are compared with the server's file before they are written,
     * also when the machine came back in the meantime.
     */
    public function hold(Server $server): void
    {
        if ($this->copy->enabled()) {
            $this->held[$server->uuid] = true;
        }
    }

    public function release(Server $server): void
    {
        unset($this->held[$server->uuid]);
    }

    /** When the oldest copy shown in this request was made; null when everything came from the server. */
    public function servedAt(Server $server): ?int
    {
        return $this->served[$server->uuid] ?? null;
    }

    /** @return string|null null when the file does not exist */
    public function read(Server $server, string $path): ?string
    {
        $path = self::clean($path);
        $kept = $this->copy->enabled() && ($this->keeps)($path);
        if ($kept) {
            $change = $this->copy->waiting($server)[$path] ?? null;
            if ($change !== null && ($change['clash'] === null || isset($this->held[$server->uuid]) || $this->copy->isDown($server))) {
                return $change['mine'];
            }
        }
        if ($this->copy->isDown($server) || ($kept && isset($this->held[$server->uuid]) && $this->copy->file($server, $path) !== null)) {
            return $this->readCopy($server, $path);
        }

        try {
            $content = $this->repo($server)->getContent($path, $this->maxBytes);
        } catch (FileNotFoundException) {
            $content = null;
        } catch (ConnectionException $e) {
            $this->down($server);
            if (! $this->copy->enabled()) {
                throw $e;
            }

            return $this->read($server, $path);
        }
        $this->up($server);
        if ($kept) {
            $this->copy->remember($server, $path, $content);
        }

        return $content;
    }

    /** For content fetched some other way (a batch of requests). */
    public function saw(Server $server, string $path, ?string $content): void
    {
        $this->up($server);
        if (($this->keeps)(self::clean($path))) {
            $this->copy->remember($server, self::clean($path), $content);
        }
    }

    /** True when reads have to go one by one through read(): the machine is down, or some files are waiting. */
    public function needsCopy(Server $server): bool
    {
        return $this->copy->enabled() && ($this->copy->isDown($server) || isset($this->held[$server->uuid]) || $this->copy->waiting($server) !== []);
    }

    /** @return array<int, array{name: string, file: bool, size: int}> */
    public function list(Server $server, string $dir): array
    {
        $dir = self::clean($dir);
        if (! $this->copy->isDown($server)) {
            try {
                $list = [];
                foreach ($this->repo($server)->getDirectory($dir) as $entry) {
                    if ((string) ($entry['name'] ?? '') !== '') {
                        $list[] = ['name' => (string) $entry['name'], 'file' => (bool) ($entry['file'] ?? true), 'size' => (int) ($entry['size'] ?? 0)];
                    }
                }
                $this->up($server);
                if (($this->keepsDir)($dir)) {
                    $this->copy->rememberDir($server, $dir, $list);
                }

                return $this->withWaiting($server, $dir, $list);
            } catch (ConnectionException $e) {
                $this->down($server);
                if (! $this->copy->enabled()) {
                    throw $e;
                }
            }
        }

        $copy = $this->copy->dir($server, $dir) ?? throw new OfflineException('The machine this server runs on did not answer, and there is no saved copy yet. One is made as soon as it is online.');

        return $this->withWaiting($server, $dir, $copy['list']);
    }

    public function write(Server $server, string $path, string $content): void
    {
        $path = self::clean($path);
        $mayWait = $this->copy->enabled() && ($this->waits)($path);
        if ($mayWait) {
            $change = $this->copy->waiting($server)[$path] ?? null;
            if (isset($this->held[$server->uuid]) || ($change !== null && $change['clash'] === null)) {
                $this->copy->queue($server, $path, $content, auth()->id());

                return;
            }
        }
        if ($this->copy->isDown($server)) {
            $mayWait ? $this->copy->queue($server, $path, $content, auth()->id()) : throw new OfflineException('This needs the server to be online. Nothing was changed.');

            return;
        }

        try {
            $this->put($server, $path, $content);
        } catch (ConnectionException $e) {
            // It may or may not have arrived: comparing with the server's file later settles that.
            $mayWait ? $this->copy->queue($server, $path, $content, auth()->id()) : throw $e;
        }
    }

    /** @param  list<string>  $names */
    public function delete(Server $server, string $dir, array $names): void
    {
        $dir = self::clean($dir);
        $paths = array_map(fn ($n) => ltrim($dir . '/' . $n, '/'), $names);
        $mayWait = $this->copy->enabled() && array_filter($paths, fn ($p) => ! ($this->waits)($p) || str_ends_with($p, '.ini')) === [];
        if ($mayWait && (isset($this->held[$server->uuid]) || $this->copy->isDown($server))) {
            foreach ($paths as $path) {
                $this->copy->queue($server, $path, null, auth()->id());
            }

            return;
        }
        if ($this->copy->isDown($server)) {
            throw new OfflineException('This needs the server to be online. Nothing was changed.');
        }
        $this->drop($server, $dir, $names);
    }

    public function makeDir(Server $server, string $name, string $parent): void
    {
        if ($this->copy->isDown($server)) {
            return; // writing the file later creates its folder
        }
        try {
            $this->repo($server)->createDirectory($name, $parent);
        } catch (ConnectionException) {
            $this->down($server);
        } catch (\Throwable) {
            // Already exists.
        }
    }

    /* ------------------------------------------------------------------ straight to the server, for the sync */

    public function fetch(Server $server, string $path): ?string
    {
        try {
            return $this->guard($server, fn () => $this->repo($server)->getContent($path, $this->maxBytes));
        } catch (FileNotFoundException) {
            return null;
        }
    }

    public function put(Server $server, string $path, string $content): void
    {
        $this->guard($server, fn () => $this->repo($server)->putContent($path, $content));
        if (($this->keeps)($path)) {
            $this->copy->remember($server, $path, $content);
        }
    }

    public function drop(Server $server, string $dir, array $names): void
    {
        $this->guard($server, fn () => $this->repo($server)->deleteFiles($dir === '' ? '/' : $dir, array_values($names)));
        foreach ($names as $name) {
            $path = ltrim($dir . '/' . $name, '/');
            if (($this->keeps)($path)) {
                $this->copy->remember($server, $path, null);
            }
        }
    }

    private function guard(Server $server, Closure $do): mixed
    {
        try {
            $result = $do();
        } catch (ConnectionException $e) {
            $this->down($server);
            throw $e;
        }
        $this->up($server);

        return $result;
    }

    /* ------------------------------------------------------------------ helpers */

    private function readCopy(Server $server, string $path): ?string
    {
        $copy = $this->copy->file($server, $path);
        if ($copy === null) {
            // The folder was listed and the file was not in it: it does not exist.
            $dir = $this->copy->dir($server, self::clean(dirname($path)));
            if ($dir !== null && ! in_array(basename($path), array_column($dir['list'], 'name'), true)) {
                return null;
            }
            throw new OfflineException('The machine this server runs on did not answer, and there is no saved copy of ' . basename($path) . ' yet.');
        }
        $this->served[$server->uuid] = min($this->served[$server->uuid] ?? PHP_INT_MAX, $copy['at']);

        return $copy['content'];
    }

    /** Files that are waiting to be created or deleted show up (or not) as if that had happened. */
    private function withWaiting(Server $server, string $dir, array $list): array
    {
        if (! $this->copy->enabled()) {
            return $list;
        }
        foreach ($this->copy->waiting($server) as $path => $change) {
            if (self::clean(dirname($path)) !== $dir || ($change['clash'] !== null && ! $this->copy->isDown($server))) {
                continue;
            }
            $list = array_values(array_filter($list, fn ($e) => $e['name'] !== basename($path)));
            if ($change['mine'] !== null) {
                $list[] = ['name' => basename($path), 'file' => true, 'size' => strlen($change['mine'])];
            }
        }

        return $list;
    }

    private function down(Server $server): void
    {
        unset($this->answered[$server->uuid]);
        $this->copy->markDown($server);
    }

    private function up(Server $server): void
    {
        $this->answered[$server->uuid] = true;
    }

    private static function clean(string $path): string
    {
        $path = trim(str_replace('\\', '/', $path), '/');

        return $path === '.' ? '' : $path;
    }
}
