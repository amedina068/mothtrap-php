<?php

declare(strict_types=1);

// The web app of the php-plain driver. It runs under php -S.

require __DIR__ . '/../../../vendor/autoload.php';

$scenario = (string) getenv('CONTRACT_SCENARIO');
Rustybar\Rustybar::init([
    'key' => getenv('RUSTYBAR_SERVER_KEY'),
    'request_body' => $scenario === 'pii_server_scrub' ? 'always' : 'never',
]);

throw new RuntimeException('contract ' . $scenario);
