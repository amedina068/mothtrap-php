<?php

declare(strict_types=1);

// PHP runs no finally block after a fatal error.

$transport = require __DIR__ . '/echo-transport.php';
$fail = true;
Mothtrap\Mothtrap::init(['release' => null, 'mode' => 'request', 'transport' => $transport, 'before_send' => static function (array $event) use (&$fail): array {
    if ($fail) {
        $fail = false;
        str_repeat('x', 1024 * 1024 * 1024);
    }

    return $event;
}]);
Mothtrap\Mothtrap::captureMessage('fatal');
