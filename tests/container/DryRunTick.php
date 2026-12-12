<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

// Runs the updates tick from this copy with --dry-run: console, restarts and notifications are printed, not sent.
$args = ['--dry-run' => true];
if (isset($argv[1])) {
    $args['--server'] = $argv[1];
}
$command = new ZomboidConfigManager\Console\UpdatesTickCommand();
$command->setLaravel(app());
exit($command->run(new Symfony\Component\Console\Input\ArrayInput($args), new Symfony\Component\Console\Output\ConsoleOutput()));
