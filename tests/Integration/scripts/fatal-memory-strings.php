<?php

declare(strict_types=1);

// Many small strings leave no free memory. The SDK must not need memory
// before it raises the limit.

require __DIR__ . '/bootstrap.php';

$data = [];
while (true) {
    $data[] = str_repeat('x', 200);
}
