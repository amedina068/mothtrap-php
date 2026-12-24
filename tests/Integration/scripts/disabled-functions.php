<?php

declare(strict_types=1);

require __DIR__ . '/../../../vendor/autoload.php';

use Mothtrap\Mothtrap;

// The host can disable getenv(), so the script gives the URL and the key.
Mothtrap::init(['url' => $argv[1], 'key' => $argv[2]]);
echo $undefinedVariable;
Mothtrap::captureException(new RuntimeException('caught'));
Mothtrap::captureMessage('a message');
echo "the app runs\n";
