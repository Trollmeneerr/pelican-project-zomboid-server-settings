<?php
// Debug helper: runs a container test and prints where an uncaught exception came from.
try {
    require $argv[1];
} catch (Throwable $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
    foreach (array_slice($e->getTrace(), 0, 25) as $f) {
        echo '  ', str_replace('/var/www/html/', '', $f['file'] ?? '?'), ':', $f['line'] ?? '?', ' ', $f['class'] ?? '', $f['type'] ?? '', $f['function'], "\n";
    }
    exit(1);
}
