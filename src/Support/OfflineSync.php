<?php

namespace ZomboidConfigManager\Support;

use App\Models\Server;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends waiting changes once a server's machine is back. Only what was changed is sent: every setting is compared with
 * the file it was based on and with the server's file now. A setting that changed in both places is never overwritten;
 * it waits until someone picks a side. The plugin says which files belong together and how to split them in settings.
 */
abstract class OfflineSync
{
    public function __construct(protected OfflineCopy $copy, protected OfflineFiles $files) {}

    /** @return array{0: string, 1: string} key and label of the group a file belongs to; a group is sent or kept as one */
    abstract protected function group(string $path): array;

    /** @return array<string, string>|null setting => value as text, or null for a file that is compared as a whole */
    abstract protected function settings(string $path, string $content): ?array;

    /** Copies the listed settings from one version of the file to another; a setting $from does not have is removed. */
    abstract protected function copySettings(string $path, string $to, array $keys, string $from): string;

    /** Files made from other files in the group: they are written without comparing. */
    protected function generated(string $path): bool
    {
        return false;
    }

    /** Keeps the server's version of a file before it is changed. */
    abstract protected function backUp(Server $server, string $path, string $content): void;

    abstract protected function mayWrite(Server $server, User $user): bool;

    protected function settingLabel(string $key): string
    {
        return str_replace("\0", ' › ', $key);
    }

    /* ------------------------------------------------------------------ what is waiting */

    public function enabled(): bool
    {
        return $this->copy->enabled();
    }

    public function hasWaiting(Server $server): bool
    {
        return $this->copy->waiting($server) !== [];
    }

    /** Something can be sent without anyone having to choose first. */
    public function canSend(Server $server): bool
    {
        return array_filter($this->copy->waiting($server), fn ($c) => $c['clash'] === null) !== [];
    }

    /** @return array<string, array{label: string, by: ?int, at: int, clash: bool, error: ?string, lines: list<string>}> */
    public function items(Server $server): array
    {
        $items = [];
        foreach ($this->copy->waiting($server) as $path => $change) {
            [$key, $label] = $this->group($path);
            $item = $items[$key] ?? ['label' => $label, 'by' => $change['by'], 'at' => 0, 'clash' => false, 'error' => null, 'lines' => []];
            $item['at'] = max($item['at'], $change['at']);
            $item['clash'] = $item['clash'] || $change['clash'] !== null;
            $item['error'] ??= $change['error'];
            $item['lines'] = [...$item['lines'], ...$this->describe($path, $change)];
            $items[$key] = $item;
        }

        return $items;
    }

    /** @return list<string> */
    private function describe(string $path, array $change): array
    {
        if (isset($change['clash']['Access'])) {
            return ['Made by someone who may no longer change this server.'];
        }
        if ($change['clash'] !== null) {
            return array_values(array_map(
                fn ($key, $c) => $this->settingLabel($key) . ': yours ' . $this->show($key, $c[0]) . ', server ' . $this->show($key, $c[1]),
                array_keys($change['clash']), $change['clash']
            ));
        }
        if ($change['mine'] === null || $this->generated($path)) {
            return [];
        }
        try {
            $mine = $this->settings($path, $change['mine']);
            $base = $mine === null ? null : ($change['base'] === null ? [] : $this->settings($path, $change['base']));
        } catch (Throwable) {
            return [];
        }
        $lines = [];
        foreach (array_keys(($mine ?? []) + ($base ?? [])) as $key) {
            if (($mine[$key] ?? null) !== ($base[$key] ?? null)) {
                $lines[] = $this->settingLabel((string) $key) . ': ' . $this->show((string) $key, $base[$key] ?? null) . ' → ' . $this->show((string) $key, $mine[$key] ?? null);
            }
        }

        return $lines;
    }

    private function show(string $key, ?string $value): string
    {
        return match (true) {
            $value === null => 'not set',
            preg_match('/pass(word)?|token|secret/i', $key) === 1 => '(hidden)',
            $value === '' => 'empty',
            default => mb_strimwidth(str_replace("\n", ' ', $value), 0, 60, '…'),
        };
    }

    /* ------------------------------------------------------------------ choosing */

    /** Takes a waiting change off the list; the server's file stays as it is. */
    public function cancel(Server $server, string $group): void
    {
        $this->copy->changeWaiting($server, fn (array $w) => array_filter($w, fn ($path) => $this->group($path)[0] !== $group, ARRAY_FILTER_USE_KEY));
    }

    /** Settles settings that changed in both places: 'mine' or 'theirs'. Takes effect at the next send. */
    public function prefer(Server $server, string $group, string $side, ?int $by): void
    {
        $this->copy->changeWaiting($server, function (array $w) use ($group, $side, $by): array {
            foreach ($w as $path => $change) {
                if ($this->group($path)[0] === $group) {
                    $w[$path] = array_replace($change, ['prefer' => $side, 'clash' => null, 'error' => null, 'by' => $by]);
                }
            }

            return $w;
        });
    }

    /* ------------------------------------------------------------------ sending */

    /** @return array{sent: list<string>, clashes: list<string>, failed: list<string>, people: list<int>, busy: bool} */
    public function send(Server $server): array
    {
        $none = ['sent' => [], 'clashes' => [], 'failed' => [], 'people' => [], 'busy' => false];
        if (! $this->canSend($server) || $server->isInConflictState()) {
            return $none;
        }

        return $this->copy->exclusively($server, function () use ($server, $none): array {
            $result = $none;
            $groups = [];
            foreach ($this->copy->waiting($server) as $path => $change) {
                $groups[$this->group($path)[0]][$path] = $change;
            }
            foreach ($groups as $changes) {
                if (array_filter($changes, fn ($c) => $c['clash'] === null) === []) {
                    continue;
                }
                $label = $this->group((string) array_key_first($changes))[1];
                try {
                    $outcome = $this->sendGroup($server, $changes);
                } catch (ConnectionException) {
                    break; // gone again: everything not sent yet keeps waiting
                } catch (Throwable $e) {
                    Log::warning('Offline changes were not accepted', ['server' => $server->id, 'what' => $label, 'error' => $e->getMessage()]);
                    $outcome = 'failed';
                    $this->annotate($server, $changes, ['error' => 'The server did not accept this yet (' . class_basename($e) . '). It is tried again every minute.']);
                }
                // Tell people once, not every minute.
                if ($outcome !== 'failed' || array_filter(array_column($changes, 'error')) === []) {
                    $result[$outcome][] = $label;
                    array_push($result['people'], ...array_filter(array_column($changes, 'by')));
                }
            }
            $result['people'] = array_values(array_unique($result['people']));
            $this->copy->flush();

            return $result;
        }) ?? ['busy' => true] + $none;
    }

    /** @return 'sent'|'clashes' */
    private function sendGroup(Server $server, array $changes): string
    {
        foreach (array_unique(array_filter(array_column($changes, 'by'))) as $id) {
            $user = User::find($id);
            if (! $user || ! $this->mayWrite($server, $user)) {
                $this->annotate($server, $changes, ['clash' => ['Access' => [null, null]]]);

                return 'clashes';
            }
        }

        $plans = [];
        $wholeClash = false;
        foreach ($changes as $path => $change) {
            $theirs = $this->files->fetch($server, $path);
            $plans[$path] = [$theirs, $this->merge($path, $change, $theirs)];
            $wholeClash = $wholeClash || ($plans[$path][1]['whole'] && $plans[$path][1]['clash'] !== []);
        }
        if ($wholeClash) {
            foreach ($plans as $path => [, $plan]) {
                $this->annotate($server, [$path => $changes[$path]], ['clash' => $plan['clash']]);
            }

            return 'clashes';
        }

        $clashed = false;
        foreach ($plans as $path => [$theirs, $plan]) {
            if ($plan['content'] !== $theirs) {
                if ($theirs !== null && ! $this->generated($path)) {
                    $this->backUp($server, $path, $theirs);
                }
                $plan['content'] === null
                    ? $this->files->drop($server, dirname($path) === '.' ? '' : dirname($path), [basename($path)])
                    : $this->files->put($server, $path, $plan['content']);
            } else {
                $this->files->saw($server, $path, $theirs);
            }
            $clashed = $clashed || $plan['clash'] !== [];
            $this->settle($server, $path, $changes[$path], $plan);
        }

        return $clashed ? 'clashes' : 'sent';
    }

    /**
     * @param  ?string  $theirs  the server's file now
     * @return array{content: ?string, clash: array<string, array{0: ?string, 1: ?string}>, whole: bool, base: ?string, mine: ?string}
     */
    public function merge(string $path, array $change, ?string $theirs): array
    {
        ['base' => $base, 'mine' => $mine, 'prefer' => $prefer] = $change;
        $done = fn (?string $content) => ['content' => $content, 'clash' => [], 'whole' => true, 'base' => $content, 'mine' => $content];
        if ($theirs === $mine || $this->generated($path) || $theirs === $base) {
            return $done($this->generated($path) && $prefer === 'theirs' ? $theirs : $mine);
        }

        $settings = $theirs === null || $mine === null || $base === null ? null : $this->settings($path, $theirs);
        if ($settings === null) {
            return match ($prefer) {
                'mine' => $done($mine),
                'theirs' => $done($theirs),
                default => ['content' => $theirs, 'clash' => [basename($path) => [$mine === null ? 'deleted' : 'changed', $theirs === null ? 'deleted' : 'changed too']], 'whole' => true, 'base' => $base, 'mine' => $mine],
            };
        }

        $old = $this->settings($path, $base);
        $new = $this->settings($path, $mine);
        $take = [];
        $clash = [];
        foreach (array_keys($old + $new) as $key) {
            $key = (string) $key;
            [$was, $want, $is] = [$old[$key] ?? null, $new[$key] ?? null, $settings[$key] ?? null];
            if ($want === $was || $want === $is) {
                continue;
            }
            if ($is === $was || $prefer === 'mine') {
                $take[] = $key;
            } elseif ($prefer !== 'theirs') {
                $clash[$key] = [$want, $is];
            }
        }
        $content = $take === [] ? $theirs : $this->copySettings($path, $theirs, $take, $mine);

        return [
            'content' => $content,
            'clash' => $clash,
            'whole' => false,
            // What stays on the list after a partial send: the server's new file, with only the open settings different.
            'base' => $clash === [] ? $content : $this->copySettings($path, $content, array_keys($clash), $base),
            'mine' => $clash === [] ? $content : $this->copySettings($path, $content, array_keys($clash), $mine),
        ];
    }

    /** Takes a sent change off the list, unless it was edited again while it was being sent. */
    private function settle(Server $server, string $path, array $sent, array $plan): void
    {
        $this->copy->changeWaiting($server, function (array $w) use ($path, $sent, $plan): array {
            $now = $w[$path] ?? null;
            if ($now === null) {
                return $w;
            }
            if ($now['mine'] !== $sent['mine']) {
                // The first edit is on the server now, so the next comparison starts from it.
                $w[$path]['base'] = $sent['mine'];
            } elseif ($plan['clash'] === []) {
                unset($w[$path]);
            } else {
                $w[$path] = array_replace($now, ['base' => $plan['base'], 'mine' => $plan['mine'], 'known' => true, 'clash' => $plan['clash'], 'prefer' => null, 'error' => null]);
            }

            return $w;
        });
    }

    private function annotate(Server $server, array $changes, array $with): void
    {
        $this->copy->changeWaiting($server, function (array $w) use ($changes, $with): array {
            foreach ($changes as $path => $change) {
                if (isset($w[$path]) && $w[$path]['mine'] === $change['mine']) {
                    $w[$path] = array_replace($w[$path], $with, isset($with['clash']) ? ['prefer' => null] : []);
                }
            }

            return $w;
        });
    }
}
