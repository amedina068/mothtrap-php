<?php

declare(strict_types=1);

// The parent has one event in the buffer when it makes a child.

use Mothtrap\Client;
use Mothtrap\Options;
use Mothtrap\Transport\TransportInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$transport = new class implements TransportInterface {
    public string $process = 'parent';

    public function send(array $items, array $sdk): array
    {
        foreach ($items as $item) {
            echo $this->process, ': ', $item['data']['message']['formatted'], "\n";
        }

        return [];
    }
};
$client = new Client(new Options(['transport' => $transport, 'release' => null, 'mode' => 'worker']));
$client->captureMessage('parent event');
$child = pcntl_fork();
if ($child === 0) {
    $transport->process = 'child';
    $client->captureMessage('child event');
    $client->flush();
    exit(0);
}
pcntl_waitpid($child, $status);
$client->flush();
