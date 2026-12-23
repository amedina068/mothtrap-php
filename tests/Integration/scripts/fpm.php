<?php

declare(strict_types=1);

// An app under PHP-FPM. FpmLogTest selects the answer of Mothtrap and the
// number of events.

use Mothtrap\Http\HttpResponse;
use Mothtrap\Http\NetworkException;
use Mothtrap\Mothtrap;
use Mothtrap\Tests\Support\FakeHttpClient;
use Mothtrap\Transport\FileStateStore;

require __DIR__ . '/../../../vendor/autoload.php';

$answer = is_string($_GET['answer'] ?? null) ? $_GET['answer'] : '';
$http = new FakeHttpClient();
$http->queue(match ($answer) {
    'down' => new NetworkException('Connection refused'),
    'refused' => FakeHttpClient::error(401, 'invalid_key'),
    'limited' => FakeHttpClient::error(429, 'rate_limited', ['Retry-After' => '300']),
    default => new HttpResponse(202, [], '{"items":[]}'),
});
Mothtrap::init([
    'url' => 'https://errors.example.com',
    'key' => ($_GET['key'] ?? '') === 'none' ? null : 'mts_0123456789abcdef0123456789abcdef',
    'release' => null,
    'http_client' => $http,
    'state_store' => new FileStateStore((string) ($_SERVER['STATE_FOLDER'] ?? '')),
]);
if ($answer !== '') {
    Mothtrap::captureMessage('x');
}
echo 'page';
