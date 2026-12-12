<?php

namespace ZomboidConfigManager\Updates;

use App\Models\Server;

/** Per-server update settings and the restart flow's state, as JSON on the panel (not on the game server). */
class UpdateState
{
    public const DEFAULTS = [
        'settings' => ['game_auto' => false, 'warn_minutes' => 5, 'check_minutes' => 5],
        'run' => ['phase' => 'idle', 'next_check_at' => 0, 'last_restart_at' => 0],
        'notified' => null,
        'last_check' => null,
    ];

    private string $dir;

    public function __construct(?string $dir = null)
    {
        $this->dir = $dir ?? storage_path('app/zomboid-config-manager/updates');
    }

    public function read(Server $server): array
    {
        $raw = is_file($this->path($server)) ? json_decode((string) file_get_contents($this->path($server)), true) : null;
        $raw = is_array($raw) ? $raw : [];

        $settings = array_merge(self::DEFAULTS['settings'], is_array($raw['settings'] ?? null) ? $raw['settings'] : []);
        $settings['game_auto'] = (bool) $settings['game_auto'];
        $settings['warn_minutes'] = max(1, min(30, (int) $settings['warn_minutes']));
        $settings['check_minutes'] = max(1, min(60, (int) $settings['check_minutes']));

        return [
            'settings' => $settings,
            'run' => array_merge(self::DEFAULTS['run'], is_array($raw['run'] ?? null) ? $raw['run'] : []),
            'notified' => is_string($raw['notified'] ?? null) ? $raw['notified'] : null,
            'last_check' => is_array($raw['last_check'] ?? null) ? $raw['last_check'] : null,
        ];
    }

    public function write(Server $server, array $state): void
    {
        if (! is_dir($this->dir)) {
            mkdir($this->dir, 0750, true);
        }
        $tmp = $this->path($server) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        rename($tmp, $this->path($server));
    }

    private function path(Server $server): string
    {
        return $this->dir . '/server-' . (int) $server->id . '.json';
    }
}
