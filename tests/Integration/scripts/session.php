<?php

declare(strict_types=1);

// PHP holds the lock of the session until the end of the script. The next
// request of the same user waits for this lock.

require __DIR__ . '/../../../vendor/autoload.php';

$transport = new class implements Mothtrap\Transport\TransportInterface {
    public function send(array $items, array $sdk): array
    {
        echo 'open: ', session_status() === PHP_SESSION_ACTIVE ? 'yes' : 'no', "\n";
        echo 'value: ', SessionStore::$saved, "\n";

        return [];
    }
};

final class SessionStore implements SessionHandlerInterface
{
    public static string $saved = '';

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string
    {
        return '';
    }

    public function write(string $id, string $data): bool
    {
        self::$saved = substr_count($data, 'cart') . '';

        return true;
    }

    public function destroy(string $id): bool
    {
        return true;
    }

    public function gc(int $max_lifetime): int
    {
        return 0;
    }
}

Mothtrap\Mothtrap::init(['release' => null, 'mode' => 'request', 'transport' => $transport]);
session_set_save_handler(new SessionStore());
ini_set('session.use_cookies', '0');
session_cache_limiter('');
session_start();
$_SESSION['cart'] = 1;
Mothtrap\Mothtrap::captureMessage('x');
