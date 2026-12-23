<?php

declare(strict_types=1);

// The parent dropped 5 events in a pause when it makes a child. The child
// drops 2 more events.

use Mothtrap\Client;
use Mothtrap\Options;
use Mothtrap\Transport\MemoryStateStore;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$process = 'parent';
$client = new Client(new Options([
    'url' => 'https://errors.example.com',
    'key' => 'mts_0123456789abcdef0123456789abcdef',
    'release' => null,
    'state_store' => new MemoryStateStore(),
    'logger' => static function (string $message) use (&$process): void {
        echo $process, ': ', $message, "\n";
    },
]));
$client->state()->startPause();
for ($i = 0; $i < 5; $i++) {
    $client->captureMessage('x');
}
$child = pcntl_fork();
if ($child === 0) {
    $process = 'child';
    $client->captureMessage('x');
    $client->captureMessage('x');
    $client->end();
    exit(0);
}
pcntl_waitpid($child, $status);
$client->end();
