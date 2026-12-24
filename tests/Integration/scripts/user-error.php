<?php

declare(strict_types=1);

require __DIR__ . '/../../../vendor/autoload.php';

if (($argv[1] ?? '') === 'app handler') {
    set_error_handler(static function (int $type, string $message): bool {
        echo 'app: ', $message, "\n";

        return true;
    });
}
if (($argv[1] ?? '') === 'app capture') {
    // The app reports the error, and then PHP ends the script.
    set_error_handler(static function (int $type, string $message, string $file, int $line): bool {
        Mothtrap\Mothtrap::captureException(new ErrorException('PHP: ' . $message, 0, $type, $file, $line));

        return false;
    });
}
Mothtrap\Mothtrap::init(['release' => null] + (($argv[1] ?? '') === 'capture' ? ['capture_error_types' => E_USER_ERROR] : []));
trigger_error('stop now', E_USER_ERROR);
echo "the app runs\n";
