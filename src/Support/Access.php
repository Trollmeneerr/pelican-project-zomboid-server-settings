<?php

namespace ZomboidConfigManager\Support;

use App\Models\Server;
use Throwable;

final class Access
{
    /** @var array<int, bool> */
    private static array $zomboid = [];

    /**
     * Project Zomboid servers: egg/startup/variables mention Zomboid or its Steam app ids
     * (380870 dedicated server, 108600 game/workshop). Returns false when it cannot tell.
     */
    public static function isZomboidServer(?Server $server): bool
    {
        if (! $server instanceof Server) {
            return false;
        }
        if (array_key_exists($server->id, self::$zomboid)) {
            return self::$zomboid[$server->id];
        }

        try {
            $egg = $server->egg;
            $chunks = [
                (string) ($egg?->name ?? ''),
                (string) ($egg?->description ?? ''),
                (string) ($egg?->startup ?? ''),
                (string) ($server->startup ?? ''),
                is_array($egg?->tags ?? null) ? implode(' ', $egg->tags) : (string) ($egg?->tags ?? ''),
                is_array($egg?->docker_images ?? null) ? implode(' ', array_values($egg->docker_images)) : (string) ($egg?->docker_images ?? ''),
            ];
            $haystack = strtolower(implode(' ', $chunks));
            $is = self::matches($haystack);

            if (! $is) {
                foreach ($server->variables ?? [] as $variable) {
                    $value = (string) ($variable->server_value ?? $variable->default_value ?? '');
                    if (self::matches(strtolower(($variable->env_variable ?? '') . ' ' . $value))) {
                        $is = true;
                        break;
                    }
                }
            }
        } catch (Throwable) {
            $is = false;
        }

        return self::$zomboid[$server->id] = $is;
    }

    private static function matches(string $haystack): bool
    {
        return str_contains($haystack, 'zomboid') || str_contains($haystack, '380870') || str_contains($haystack, '108600');
    }

    /** Owner, root admins and subusers holding every listed permission (e.g. "file.update"). */
    public static function allows(Server $server, $user, array $permissions): bool
    {
        if (! $user) {
            return false;
        }
        try {
            if (method_exists($user, 'isRootAdmin') && $user->isRootAdmin()) {
                return true;
            }
            if ((int) $server->owner_id === (int) $user->id) {
                return true;
            }
            $subuser = $server->subusers()->where('user_id', $user->id)->first();
            if (! $subuser) {
                return false;
            }
            $have = array_map(fn ($p) => is_object($p) && property_exists($p, 'value') ? $p->value : (string) $p, (array) $subuser->permissions);
            foreach ($permissions as $needed) {
                if (! in_array($needed, $have, true)) {
                    return false;
                }
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
