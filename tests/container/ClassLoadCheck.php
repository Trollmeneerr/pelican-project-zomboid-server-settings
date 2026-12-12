<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

// Loads every class under src/ from this copy, so a typo or a missing import fails here, not on the live panel.
$root = dirname(__DIR__, 2) . '/src';
$problems = 0;
$count = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $count++;
    $class = 'ZomboidConfigManager\\' . str_replace('/', '\\', substr($file->getPathname(), strlen($root) + 1, -4));
    try {
        if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class) && ! enum_exists($class)) {
            echo "MISSING {$class}\n";
            $problems++;
        } elseif (! str_starts_with((new ReflectionClass($class))->getFileName(), $root)) {
            echo "LOADED FROM ELSEWHERE {$class}\n";
            $problems++;
        }
    } catch (Throwable $e) {
        echo "ERROR {$class}: {$e->getMessage()}\n";
        $problems++;
    }
}
echo "{$count} files, {$problems} problems\n";
exit($problems === 0 ? 0 : 1);
