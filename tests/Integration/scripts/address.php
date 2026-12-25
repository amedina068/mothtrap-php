<?php

declare(strict_types=1);

// A web page for ClientAddressTest. It prints the event of the request.

use Mothtrap\Client;
use Mothtrap\Options;
use Mothtrap\Transport\MemoryTransport;

require __DIR__ . '/../../../vendor/autoload.php';

/** @var array{options: array<string, mixed>, user?: array<string, mixed>|null, address: string|null, event?: array<string, mixed>} $case */
$case = json_decode((string) $_GET['case'], true);
if ($case['address'] === null) {
    unset($_SERVER['REMOTE_ADDR']);
} else {
    $_SERVER['REMOTE_ADDR'] = $case['address'];
}
$transport = new MemoryTransport();
$client = new Client(new Options($case['options'] + ['transport' => $transport, 'release' => null]));
if (array_key_exists('user', $case)) {
    $client->getScope()->setUser($case['user']);
}
$client->captureMessage('x', fields: $case['event'] ?? []);
$client->flush();
echo json_encode($transport->events()[0]);
