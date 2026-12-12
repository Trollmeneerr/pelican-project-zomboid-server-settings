<?php

declare(strict_types=1);

/** Standalone: php tests/UpdateRulesTest.php */
$root = dirname(__DIR__);
require $root . '/src/Updates/UpdateChecker.php';
require $root . '/src/Updates/Notifier.php';

use ZomboidConfigManager\Updates\Notifier;
use ZomboidConfigManager\Updates\UpdateChecker;

function assertTrue(bool $cond, string $message): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$r = UpdateChecker::outdatedItems(['1', '2', '3', '4'], ['1' => 1000, '2' => 1000, '4' => 1000], ['1' => 1301, '2' => 1300, '3' => 9999]);
assertTrue($r['outdated'] === ['1'] && $r['missing'] === ['3'], 'skew 300, missing, no steam time skipped');
assertTrue(Notifier::fingerprint([['id' => '2', 'steam' => 5], ['id' => '1', 'steam' => 9]]) === '1:9,2:5', 'fingerprint sorted');
assertTrue(Notifier::fingerprint([]) === null, 'empty fingerprint');

assertTrue(UpdateChecker::gameOutdated(100, 101) === true, 'newer build = outdated');
assertTrue(UpdateChecker::gameOutdated(200, 100) === false, 'installed newer than the branch = not outdated');
assertTrue(UpdateChecker::gameOutdated(100, 100) === false && UpdateChecker::gameOutdated(null, 100) === false && UpdateChecker::gameOutdated(100, null) === false, 'equal or unknown = not outdated');

echo "All UpdateRulesTest assertions passed.\n";
