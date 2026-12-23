<?php

declare(strict_types=1);

// The crash is event 50, and a worker sends at 50 events. The exception
// handler of the app must run before the send.

require __DIR__ . '/../../../vendor/autoload.php';

$transport = new class implements Mothtrap\Transport\TransportInterface {
    public function send(array $items, array $sdk): array
    {
        echo 'send ', count($items), "\n";

        return [];
    }
};
set_exception_handler(static function (Throwable $error): void {
    echo 'app handler', "\n";
});
Mothtrap\Mothtrap::init(['release' => null, 'mode' => 'worker', 'transport' => $transport]);
for ($i = 1; $i < Mothtrap\Client::WORKER_MAX_ITEMS; $i++) {
    Mothtrap\Mothtrap::captureMessage('x');
}

throw new RuntimeException('crash');
