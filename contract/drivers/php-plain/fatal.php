<?php

declare(strict_types=1);

require __DIR__ . '/../../../vendor/autoload.php';

Rustybar\Rustybar::init([
    'key' => getenv('RUSTYBAR_SERVER_KEY'),'mode' => 'request']);

$data = [];
while (true) {
    $data[] = str_repeat('x', 1024 * 1024);
}
