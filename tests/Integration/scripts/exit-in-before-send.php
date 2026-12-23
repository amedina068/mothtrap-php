<?php

declare(strict_types=1);

// PHP runs no finally block after exit().

$transport = require __DIR__ . '/echo-transport.php';
$exit = true;
Mothtrap\Mothtrap::init(['release' => null, 'mode' => 'request', 'transport' => $transport, 'before_send' => static function (array $event) use (&$exit): array {
    if ($exit) {
        $exit = false;
        exit(0);
    }

    return $event;
}]);
register_shutdown_function(static fn() => Mothtrap\Mothtrap::captureMessage('from the shutdown function of the app'));
Mothtrap\Mothtrap::captureMessage('exit');
