<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

// Read-only: lists who would be notified for server 24 (no notification is sent).
$server = App\Models\Server::find(24);
$users = app(ZomboidConfigManager\Updates\Notifier::class)->recipients($server);
assertTrue($users->count() >= 1, 'at least one recipient');
assertTrue($users->pluck('id')->unique()->count() === $users->count(), 'deduplicated');
assertTrue($users->contains('id', $server->owner_id), 'owner included');
echo 'Recipients: ' . $users->count() . " (ids " . $users->pluck('id')->implode(',') . ")\n";
