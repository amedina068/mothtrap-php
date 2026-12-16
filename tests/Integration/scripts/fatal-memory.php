<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$data = [];
while (true) {
    $data[] = str_repeat('x', 1024 * 1024);
}
