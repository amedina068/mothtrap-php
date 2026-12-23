<?php

declare(strict_types=1);

// A send fails, and then the process makes a child, as a queue worker or a
// parallel test runner does. The argument is the URL of Mothtrap. With a host
// name that the DNS server does not answer, curl has a thread at the fork.

use Mothtrap\Client;
use Mothtrap\Http\CurlClient;
use Mothtrap\Options;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$http = new CurlClient(false);
$client = new Client(new Options([
    'url' => $argv[1],
    'key' => 'mts_0123456789abcdef0123456789abcdef',
    'http_client' => $http,
    'state_store' => new Mothtrap\Transport\MemoryStateStore(),
    'release' => null,
    'logger' => static fn(string $message) => null,
]));
$client->captureMessage('x');
echo $client->flush()[0]->code, "\n";
$child = pcntl_fork();
if ($child === 0) {
    unset($client, $http);
    exit(0);
}
for ($wait = 0; $wait < 100 && pcntl_waitpid($child, $status, WNOHANG) === 0; $wait++) {
    usleep(50_000);
}
if ($wait === 100) {
    posix_kill($child, SIGKILL);
    pcntl_waitpid($child, $status);
}
echo $wait === 100 ? 'the child hangs' : 'the child ended', "\n";
