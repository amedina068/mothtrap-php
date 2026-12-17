<?php

declare(strict_types=1);

// The router of a php -S server for HttpClientLimitsTest.

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
http_response_code(202);
header('Content-Type: application/json');

if ($path === '/big') {
    // One MiB of JSON. The clients keep only the first 64 KiB.
    echo '{"pad":"' . str_repeat('x', 1024 * 1024) . '"}';

    return;
}

if ($path === '/slow') {
    // One byte every 0.2 seconds for 4 seconds.
    header('Content-Length: 20');
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    ob_implicit_flush(true);
    for ($i = 0; $i < 20; $i++) {
        echo 'x';
        flush();
        usleep(200_000);
    }

    return;
}

echo '{}';
