<?php

declare(strict_types=1);

// An app can turn some PHP errors into exceptions. PHP does not tell the mask
// of the handler.
set_error_handler(static function (int $level): void {
    if ($level !== E_USER_WARNING) {
        throw new LogicException('The handler of the app got an error of another type.');
    }
    echo "app: E_USER_WARNING\n";
    // With no "return false", PHP writes no warning of its own.
}, E_USER_WARNING);

require __DIR__ . '/../../../vendor/autoload.php';

Mothtrap\Mothtrap::init(['release' => 'scripts@1.0.0'] + match ($argv[1] ?? '') {
    'same types' => ['error_types' => E_USER_WARNING],
    'capture' => ['capture_error_types' => E_ALL],
    default => [],
});
ini_set('display_errors', '0');
ini_set('log_errors', '0');
echo $undefinedVariable;
ini_set('log_errors', '1');
trigger_error('a user warning', E_USER_WARNING);
Mothtrap\Mothtrap::captureMessage('x');
echo "the app runs\n";
