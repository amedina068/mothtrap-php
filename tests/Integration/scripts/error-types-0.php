<?php

declare(strict_types=1);

require __DIR__ . '/../../../vendor/autoload.php';

Mothtrap\Mothtrap::init(['release' => 'scripts@1.0.0', 'error_types' => 0]);
echo 'handler: ', set_error_handler(null) === null ? 'none' : 'the SDK', "\n";
ini_set('display_errors', '0');
ini_set('log_errors', '0');
echo $undefinedVariable;
Mothtrap\Mothtrap::captureMessage('x');
