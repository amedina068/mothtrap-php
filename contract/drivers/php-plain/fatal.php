<?php

declare(strict_types=1);

require __DIR__ . '/../../../vendor/autoload.php';

Mothtrap\Mothtrap::init([
    'key' => getenv('MOTHTRAP_SERVER_KEY'),
    'mode' => 'request',
    'state_store' => new Mothtrap\Transport\FileStateStore($argv[1]),
]);

$data = [];
while (true) {
    $data[] = str_repeat('x', 1024 * 1024);
}
