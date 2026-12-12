<?php

declare(strict_types=1);

/**
 * Boots the panel inside the pelican-panel container with this plugin's classes loaded from the copy in
 * /tmp/zcm-check (not the live plugin), and offers an in-memory ServerFiles so nothing reaches Wings.
 * Run: docker exec pelican-panel php /tmp/zcm-check/tests/container/<Test>.php
 */
$pluginRoot = dirname(__DIR__, 2);
chdir('/var/www/html');
require 'vendor/autoload.php';
spl_autoload_register(function (string $class) use ($pluginRoot): void {
    $prefix = 'ZomboidConfigManager\\';
    if (str_starts_with($class, $prefix)) {
        $file = $pluginRoot . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
}, true, true);
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config()->set('zomboid-config-manager', require $pluginRoot . '/config/zomboid-config-manager.php');
app('translator')->addNamespace('zomboid-config-manager', $pluginRoot . '/lang');

function assertTrue(bool $cond, string $message): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

/** In-memory server volume. Paths are relative to the server root, like Wings. */
class FakeServerFiles extends ZomboidConfigManager\Support\ServerFiles
{
    /** @var array<string, string> */
    public array $files = [];

    /** @var list<string> */
    public array $writes = [];

    /** When true every read fails like a node that does not answer (not like a missing file). */
    public bool $failReads = false;

    public function readStrict(App\Models\Server $server, string $path): ?string
    {
        if ($this->failReads) {
            throw new RuntimeException('node did not answer');
        }

        return $this->files[ltrim($path, '/')] ?? null;
    }

    public function list(App\Models\Server $server, string $dir, bool $fresh = false): array
    {
        $dir = trim($dir, '/');
        $out = [];
        $seenDirs = [];
        foreach ($this->files as $path => $content) {
            if (dirname($path) === $dir || ($dir === '' && dirname($path) === '.')) {
                $out[] = ['name' => basename($path), 'file' => true, 'size' => strlen($content)];
            } elseif (str_starts_with($path, $dir . '/')) {
                $sub = explode('/', substr($path, strlen($dir) + 1))[0];
                if (! isset($seenDirs[$sub])) {
                    $seenDirs[$sub] = true;
                    $out[] = ['name' => $sub, 'file' => false, 'size' => 0];
                }
            }
        }
        if ($out === [] && ! array_filter(array_keys($this->files), fn ($p) => str_starts_with($p, $dir . '/'))) {
            throw new RuntimeException('not found');
        }

        return $out;
    }

    public function read(App\Models\Server $server, string $path): string
    {
        if ($this->failReads) {
            return '';
        }

        return $this->files[ltrim($path, '/')] ?? '';
    }

    public function write(App\Models\Server $server, string $path, string $content): void
    {
        $this->files[ltrim($path, '/')] = $content;
        $this->writes[] = ltrim($path, '/');
    }

    public function delete(App\Models\Server $server, string $dir, array $names): void
    {
        foreach ($names as $name) {
            $prefix = trim($dir, '/') . '/' . $name;
            foreach (array_keys($this->files) as $path) {
                if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                    unset($this->files[$path]);
                }
            }
            $this->writes[] = 'DELETE ' . $prefix;
        }
    }

    public function ensureDir(App\Models\Server $server, string $relativeDir): void {}

    public function configDir(App\Models\Server $server): string
    {
        return '.cache/Server';
    }
}

function fakeFiles(): FakeServerFiles
{
    $fs = new FakeServerFiles();
    app()->instance(ZomboidConfigManager\Support\ServerFiles::class, $fs);

    return $fs;
}

/** An unsaved server model shaped like BTBZomboid, so nothing can reach a real node by accident. */
function fakeServer(int $id = 990001, string $saveName = 'BTBZomb1'): App\Models\Server
{
    $server = new App\Models\Server();
    $server->id = $id;
    $server->uuid = '00000000-0000-0000-0000-' . str_pad((string) $id, 12, '0', STR_PAD_LEFT);
    $server->name = 'Test Zomboid';
    $server->startup = './ProjectZomboid64 -cachedir=/home/container/.cache -servername "{{SERVER_NAME}}"';
    $var = new stdClass();
    $var->env_variable = 'SERVER_NAME';
    $var->server_value = $saveName;
    $var->default_value = $saveName;
    $server->setRelation('variables', collect([$var]));

    return $server;
}

/** Livewire::test() leaves a fake livewire.update request behind; plain mounts after it need a clean one. */
function freshRequest(): void
{
    $request = Illuminate\Http\Request::create('/');
    app()->instance('request', $request);
    Illuminate\Support\Facades\Facade::clearResolvedInstance('request');
}
