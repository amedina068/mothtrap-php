<?php

declare(strict_types=1);

// An app under PHP-FPM. FpmLogTest selects the answer of Mothtrap, the key and
// the state store.

use Mothtrap\Http\HttpResponse;
use Mothtrap\Http\NetworkException;
use Mothtrap\Mothtrap;
use Mothtrap\Tests\Support\CountingStateStore;
use Mothtrap\Tests\Support\FakeHttpClient;
use Mothtrap\Time;

require __DIR__ . '/../../../vendor/autoload.php';

// The time stands still in a request. If not, a busy computer can make one call
// of the state store slower than its limit, and then the SDK keeps no line.
$now = microtime(true);
Time::useClock(static fn(): float => $now);

$answer = is_string($_GET['answer'] ?? null) ? $_GET['answer'] : '';
$http = new FakeHttpClient();
$http->queue(match ($answer) {
    'down' => new NetworkException('Connection refused'),
    // A system message in Latin-1.
    'latin1' => new NetworkException("Connexion refus\xE9e"),
    'refused' => FakeHttpClient::error(401, 'invalid_key'),
    'limited' => FakeHttpClient::error(429, 'rate_limited', ['Retry-After' => '300']),
    default => new HttpResponse(202, [], '{"items":[]}'),
});
Mothtrap::init([
    'url' => 'https://errors.example.com',
    'key' => ($_GET['key'] ?? '') === 'none' ? null : 'mts_0123456789abcdef0123456789abcdef',
    'release' => null,
    'http_client' => $http,
    'state_store' => ($_GET['store'] ?? '') === 'custom' ? new CountingStateStore((string) ($_SERVER['STORE_CALLS'] ?? '')) : null,
]);
if ($answer !== '') {
    Mothtrap::captureMessage('x');
}
echo 'page';
