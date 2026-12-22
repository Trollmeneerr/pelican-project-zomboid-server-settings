<?php

namespace ZomboidConfigManager\Support;

use App\Models\Server;
use App\Models\User;
use Closure;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/** The background half: every minute, send what waits and see if machines that were down are back; every 15 minutes, refresh the copies. */
final class OfflineTick
{
    public const REFRESH_SECONDS = 900;

    public function __construct(private OfflineCopy $copy, private OfflineFiles $files, private OfflineSync $sync) {}

    /**
     * @param  iterable<Server>  $servers
     * @param  Closure(Server): list<string>  $refresh  reads every settings file through OfflineFiles, returns the paths ([] = could not tell)
     * @return list<string> what happened, for the command's output
     */
    public function run(iterable $servers, Closure $refresh, string $appliesWhen): array
    {
        $log = [];
        $nodes = [];
        foreach ($servers as $server) {
            if ($server->isInConflictState()) {
                continue;
            }
            $send = $this->sync->canSend($server);
            $tried = 'offline-tried:' . $server->uuid;
            $stale = $this->copy->enabled() && time() - $this->copy->refreshedAt($server) >= self::REFRESH_SECONDS && ! Cache::has($tried);
            if (! $send && ! $stale && ! $this->copy->isDown($server)) {
                continue;
            }
            try {
                // One question per machine, however many servers it runs.
                if (! ($nodes[$server->node_id] ??= $this->files->probe($server))) {
                    Cache::put($tried, true, 300);
                    $log[] = "#{$server->id} {$server->name}: offline";

                    continue;
                }
                if ($send) {
                    $result = $this->sync->send($server);
                    $this->tell($server, $result, $appliesWhen);
                    $log[] = "#{$server->id} {$server->name}: sent " . count($result['sent']) . ', to choose ' . count($result['clashes']) . ', not accepted ' . count($result['failed']);
                }
                if ($stale) {
                    Cache::put($tried, true, 300);
                    $paths = $refresh($server);
                    if ($paths !== [] && ! $this->copy->isDown($server)) {
                        $this->copy->markRefreshed($server, $paths);
                        Cache::forget($tried);
                        $log[] = "#{$server->id} {$server->name}: copied " . count($paths) . ' files';
                    }
                }
            } catch (Throwable $e) {
                Log::error('Offline copy: background run failed', ['server' => $server->id, 'error' => $e->getMessage()]);
                $log[] = "#{$server->id} {$server->name}: {$e->getMessage()}";
            }
        }
        $this->copy->flush();

        return $log;
    }

    /** Copies of servers that no longer exist, or of a feature that was switched off, are deleted. */
    public function tidy(): void
    {
        foreach ($this->copy->uuids() as $uuid) {
            $server = Server::query()->where('uuid', $uuid)->first();
            if ($server === null || (! $this->copy->enabled() && ! $this->sync->hasWaiting($server))) {
                $this->copy->forget($uuid);
            }
        }
    }

    private function tell(Server $server, array $result, string $appliesWhen): void
    {
        $people = User::query()->whereIn('id', $result['people'])->get();
        if ($people->isEmpty()) {
            return;
        }
        if ($result['sent'] !== []) {
            Notification::make()->title("{$server->name}: your changes were sent")->body(implode(', ', $result['sent']) . '. ' . $appliesWhen)->success()->sendToDatabase($people);
        }
        if ($result['clashes'] !== []) {
            Notification::make()->title("{$server->name}: your choice is needed")->body(implode(', ', $result['clashes']) . ' also changed on the server. Nothing was overwritten. Open its settings page to choose.')->warning()->sendToDatabase($people);
        }
        if ($result['failed'] !== []) {
            Notification::make()->title("{$server->name}: changes not sent yet")->body(implode(', ', $result['failed']) . ' was not accepted by the server. It is tried again every minute.')->warning()->sendToDatabase($people);
        }
    }
}
