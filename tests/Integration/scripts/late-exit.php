<?php

declare(strict_types=1);

// A shutdown function of the app ends the script with exit() or an exception,
// so PHP does not run the shutdown functions after it. The arguments are: how
// the function ends, and what the app did before.

require __DIR__ . '/../../../vendor/autoload.php';

[, $end, $before] = $argv;
Mothtrap\Mothtrap::init(['release' => null, 'mode' => 'request', 'register_error_handlers' => $before !== 'no handlers']);
register_shutdown_function(static function () use ($end): void {
    if ($end === 'throw') {
        throw new RuntimeException('from the shutdown function');
    }
    exit(3);
});
Mothtrap\Mothtrap::captureMessage('before');
if ($before === 'fatal') {
    eval('final class Late implements Iterator {}');
}
if ($before === 'fork') {
    $child = pcntl_fork();
    if ($child === 0) {
        Mothtrap\Mothtrap::captureMessage('child');
        exit(0);
    }
    pcntl_waitpid($child, $status);
}
if ($before === 'crash') {
    throw new RuntimeException('crash');
}
