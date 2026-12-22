<?php

namespace ZomboidConfigManager\Support;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;
use ZomboidConfigManager\Workshop\ModList;

/**
 * Wings file access for one request: memoises directory listings and the resolved config dir,
 * so a page load lists `.cache/Server` once instead of once per helper.
 */
class ServerFiles
{
    public const DEFAULT_SERVER_DIR = '.cache/Server';

    private const MAX_READ = 8 * 1024 * 1024;

    /** @var array<string, array<int, array{name: string, file: bool, size: int}>> */
    private array $listings = [];

    /** @var array<int, string> */
    private array $configDirs = [];

    public function repo(Server $server): DaemonFileRepository
    {
        return $this->offline()->repo($server);
    }

    /** Every read and write goes through here, so pages keep working while the server's machine is unreachable. */
    private function offline(): OfflineFiles
    {
        return app(OfflineFiles::class);
    }

    /** Forget what this request read, after waiting changes were sent. */
    public function forgetServer(Server $server): void
    {
        foreach (['listings', 'contents'] as $memo) {
            $this->{$memo} = array_filter($this->{$memo}, fn ($key) => ! str_starts_with($key, $server->uuid . '|'), ARRAY_FILTER_USE_KEY);
        }
    }

    /** The settings files worth a copy: a save's ini and lua files, the mod list and the shared spawn regions. */
    public static function isSettingsFile(string $path): bool
    {
        return $path === ModList::FILE
            || basename($path) === 'pz_custom_spawns.json'
            || (preg_match('/\.(ini|lua)$/i', $path) === 1 && self::isConfigDir(dirname($path)));
    }

    public static function isConfigDir(string $dir): bool
    {
        return basename($dir) === 'Server' || in_array($dir, (array) config('zomboid-config-manager.config_dirs', []), true);
    }

    /** Map folders the plugin makes from the spawn regions. */
    public static function isGeneratedFile(string $path): bool
    {
        return str_starts_with($path, 'media/maps/');
    }

    /**
     * Normalised directory listing. Throws when the node cannot be reached or the folder is missing.
     *
     * @return array<int, array{name: string, file: bool, size: int}>
     */
    public function list(Server $server, string $dir, bool $fresh = false): array
    {
        $key = $server->uuid . '|' . trim($dir, '/');
        if (! $fresh && isset($this->listings[$key])) {
            return $this->listings[$key];
        }

        return $this->listings[$key] = $this->offline()->list($server, $dir);
    }

    /** @return array<int, array{name: string, file: bool, size: int}>|null null when the folder cannot be listed */
    public function tryList(Server $server, string $dir): ?array
    {
        try {
            return $this->list($server, $dir);
        } catch (Throwable) {
            return null;
        }
    }

    /** @var array<string, string> what this request last read or wrote, per server and path */
    private array $contents = [];

    public function read(Server $server, string $path): string
    {
        try {
            $content = $this->offline()->read($server, $path);
            if ($content !== null) {
                $this->contents[$server->uuid . '|' . $path] = $content;
            }

            return $content ?? '';
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * Like read(), but tells a missing file (null) apart from a node that did not answer or refused (throws).
     * Use it wherever "empty" would lead to writing over something that exists.
     */
    public function readStrict(Server $server, string $path): ?string
    {
        try {
            $content = $this->offline()->read($server, $path);
        } catch (Throwable $e) {
            throw new \RuntimeException("Could not read {$path} from the game server node, so nothing was changed.", 0, $e);
        }
        if ($content !== null) {
            $this->contents[$server->uuid . '|' . $path] = $content;
        }

        return $content;
    }

    /**
     * Reads several files at once (one concurrent batch of Wings requests instead of one round trip each).
     * Anything that fails in the batch, or a node whose identity does not check out, falls back to read().
     *
     * @param  array<int, string>  $paths
     * @return array<string, string> path => content ('' when missing)
     */
    public function readMany(Server $server, array $paths): array
    {
        $paths = array_values(array_unique($paths));
        $out = [];
        $node = $server->node;
        if (count($paths) > 1 && $node && ! $this->offline()->needsCopy($server)) {
            try {
                $responses = Http::pool(function (Pool $pool) use ($paths, $server, $node) {
                    foreach ($paths as $i => $path) {
                        $pool->as((string) $i)
                            ->acceptJson()
                            ->withToken($node->daemon_token)
                            ->withOptions(['verify' => app()->environment('production')])
                            ->timeout((int) config('panel.guzzle.timeout', 15))
                            ->connectTimeout((int) config('panel.guzzle.connect_timeout', 5))
                            ->baseUrl($node->getConnectionAddress())
                            ->get("/api/servers/{$server->uuid}/files/contents", ['file' => $path]);
                    }
                });
                foreach ($paths as $i => $path) {
                    $r = $responses[(string) $i] ?? null;
                    $agent = $r instanceof Response ? $r->header('User-Agent') : '';
                    $trusted = preg_match('/^Pelican Wings\/\S+ \(id:(\w*)\)$/', $agent, $m) === 1 && hash_equals((string) $node->daemon_token_id, $m[1]);
                    if ($r instanceof Response && $trusted && $r->status() === 404) {
                        $out[$path] = '';
                        $this->offline()->saw($server, $path, null);
                    } elseif ($r instanceof Response && $trusted && $r->successful() && strlen($r->body()) <= self::MAX_READ) {
                        $out[$path] = $this->contents[$server->uuid . '|' . $path] = $r->body();
                        $this->offline()->saw($server, $path, $r->body());
                    }
                }
            } catch (Throwable) {
                // fall through to sequential reads
            }
        }
        foreach ($paths as $path) {
            $out[$path] ??= $this->read($server, $path);
        }

        return $out;
    }

    /** Skips the write when this request already saw exactly this content in the file. */
    public function write(Server $server, string $path, string $content): void
    {
        $key = $server->uuid . '|' . $path;
        if (($this->contents[$key] ?? null) === $content) {
            return;
        }
        $this->offline()->write($server, $path, $content);
        $this->contents[$key] = $content;
        $this->forgetListing($server, dirname($path));
    }

    public function delete(Server $server, string $dir, array $names): void
    {
        if ($names !== []) {
            $this->offline()->delete($server, $dir, array_values($names));
            foreach ($names as $name) {
                unset($this->contents[$server->uuid . '|' . rtrim($dir, '/') . '/' . $name]);
            }
        }
        $this->forgetListing($server, $dir);
    }

    /** Creates every missing segment of a relative directory. */
    public function ensureDir(Server $server, string $relativeDir): void
    {
        $clean = trim($relativeDir, '/');
        if ($clean === '' || $clean === '.') {
            return;
        }

        $parent = '/';
        foreach (explode('/', $clean) as $segment) {
            if ($segment === '') {
                continue;
            }
            $this->offline()->makeDir($server, $segment, $parent);
            $parent = $parent === '/' ? $segment : "{$parent}/{$segment}";
        }
    }

    /** Where the save files live: `-cachedir=` from the startup line, else the first of .cache/Server or Zomboid/Server that exists. */
    public function configDir(Server $server): string
    {
        if (isset($this->configDirs[$server->id])) {
            return $this->configDirs[$server->id];
        }

        $startup = '';
        try {
            $startup = (string) ($server->startup ?? '');
            if ($startup === '') {
                $startup = (string) ($server->egg?->startup ?? '');
            }
        } catch (Throwable) {
        }

        if ($startup !== '' && preg_match('/-cachedir(?:=|\s+)["\']?([^"\'\s]+)["\']?/i', $startup, $m)) {
            $relative = self::containerRelative($m[1]);

            return $this->configDirs[$server->id] = $relative !== '' ? "{$relative}/Server" : 'Server';
        }

        $candidates = (array) config('zomboid-config-manager.config_dirs', ['.cache/Server', 'Zomboid/Server']);
        foreach ($candidates as $candidate) {
            $candidate = trim((string) $candidate, '/');
            if ($candidate === '' || str_contains($candidate, '..')) {
                continue;
            }
            if ($this->tryList($server, $candidate) !== null) {
                return $this->configDirs[$server->id] = $candidate;
            }
        }

        return $this->configDirs[$server->id] = self::DEFAULT_SERVER_DIR;
    }

    /** A sibling of the config dir (its parent folder), e.g. pz_custom_spawns.json or "Sandbox Presets". */
    public static function besideConfigDir(string $configDir, string $name): string
    {
        $parent = dirname(trim($configDir, '/'));

        return ($parent === '.' || $parent === '') ? $name : "{$parent}/{$name}";
    }

    public static function containerRelative(string $path): string
    {
        $normalized = str_replace('\\', '/', trim($path));
        $normalized = preg_replace('#^/home/container(?:/|$)#', '', $normalized) ?? $normalized;
        $normalized = preg_replace('#^\./+#', '', $normalized) ?? $normalized;

        return trim($normalized, '/');
    }

    /** Panel-side storage shared by every server (ini presets, panel spawn library). */
    public static function panelDataDir(): string
    {
        try {
            return storage_path('app/zomboid-config-manager');
        } catch (Throwable) {
            return sys_get_temp_dir() . '/zomboid-config-manager';
        }
    }

    private function forgetListing(Server $server, string $dir): void
    {
        unset($this->listings[$server->uuid . '|' . trim($dir, '/')]);
    }
}
