<?php

declare(strict_types=1);

/** Standalone: php tests/ServerLogsTest.php */
require dirname(__DIR__) . '/src/Support/ServerLogs.php';

use ZomboidConfigManager\Support\ServerLogs;

function assertTrue(bool $cond, string $message): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

// Project Zomboid names logs dd-MM-yy_HH-mm-ss_DebugLog-server.txt, so a plain name sort is wrong (review finding 8).
$names = ['31-11-26_23-59-00_DebugLog-server.txt', '01-12-26_08-00-00_DebugLog-server.txt', '01-12-26_07-00-00_DebugLog-server.txt', 'console.txt', '15-01-27_00-00-01_chat.txt'];
assertTrue(ServerLogs::newest($names) === '01-12-26_08-00-00_DebugLog-server.txt', 'newest by date in the name');
assertTrue(ServerLogs::newest(['05-01-27_10-00-00_DebugLog-server.txt', '28-12-26_10-00-00_DebugLog-server.txt']) === '05-01-27_10-00-00_DebugLog-server.txt', 'across a year');
assertTrue(ServerLogs::newest(['console.txt']) === null, 'no server log');
assertTrue(ServerLogs::newest(['DebugLog-server.txt', '01-12-26_08-00-00_DebugLog-server.txt']) === '01-12-26_08-00-00_DebugLog-server.txt', 'dated wins over undated');

echo "All ServerLogsTest assertions passed.\n";
