<?php

declare(strict_types=1);

// The web app of the php-plain driver. It runs under php -S.

require __DIR__ . '/../../../vendor/autoload.php';

$scenario = (string) getenv('CONTRACT_SCENARIO');
Mothtrap\Mothtrap::init([
    'key' => getenv('MOTHTRAP_SERVER_KEY'),
    'state_store' => new Mothtrap\Transport\FileStateStore((string) getenv('CONTRACT_STATE_FOLDER')),
    'request_body' => $scenario === 'pii_server_scrub' ? 'always' : 'never',
]);

throw new RuntimeException('contract ' . $scenario);
