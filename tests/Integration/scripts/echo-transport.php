<?php

declare(strict_types=1);

require __DIR__ . '/../../../vendor/autoload.php';

// Writes the text of each event.
return new class implements Mothtrap\Transport\TransportInterface {
    public function send(array $items, array $sdk): array
    {
        foreach ($items as $item) {
            echo 'sent: ', $item['data']['message']['formatted'] ?? $item['data']['exceptions'][0]['message'], "\n";
        }

        return [];
    }
};
