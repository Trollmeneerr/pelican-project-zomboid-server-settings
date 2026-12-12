<?php

namespace ZomboidConfigManager\Updates;

use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;

/** Panel (bell) notifications about updates, for every root admin and the server's owner. */
class Notifier
{
    /** Identifies one set of available updates, so the same updates are announced once. */
    public static function fingerprint(array $mods): ?string
    {
        if ($mods === []) {
            return null;
        }
        $parts = array_map(fn ($m) => $m['id'] . ':' . $m['steam'], $mods);
        sort($parts, SORT_STRING);

        return implode(',', $parts);
    }

    /** @return Collection<int, User> */
    public function recipients(Server $server): Collection
    {
        $users = User::role(Role::ROOT_ADMIN)->get();
        if ($server->user) {
            $users->push($server->user);
        }

        return $users->unique('id')->values();
    }

    public function send(Server $server, string $title, string $body, string $status = 'info'): void
    {
        $recipients = $this->recipients($server);
        if ($recipients->isEmpty()) {
            return;
        }
        Notification::make()->title($title)->body($body)->status($status)->sendToDatabase($recipients);
    }
}
