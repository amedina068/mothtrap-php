<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Integration;

use Mothtrap\Http\CurlClient;
use Mothtrap\Http\HttpClientInterface;
use Mothtrap\Http\HttpResponse;
use Mothtrap\Http\NetworkException;
use Mothtrap\Http\StreamClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Audit P12: the response body has a size cap, and the stream client has a
 * total timeout. A php -S server sends a large body and a slow body.
 */
final class HttpClientLimitsTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;

    private static string $url = '';

    public static function setUpBeforeClass(): void
    {
        for ($try = 0; $try < 5 && self::$server === null; $try++) {
            $port = random_int(20000, 60000);
            $process = proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/scripts/http-router.php'],
                [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
            );
            if (! is_resource($process)) {
                continue;
            }
            for ($wait = 0; $wait < 50; $wait++) {
                $socket = @fsockopen('127.0.0.1', $port, $code, $message, 0.1);
                if ($socket !== false) {
                    fclose($socket);
                    self::$server = $process;
                    self::$url = 'http://127.0.0.1:' . $port;
                    break;
                }
                usleep(50_000);
            }
            if (self::$server === null) {
                proc_terminate($process);
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
        }
        self::$server = null;
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            self::markTestSkipped('The php -S server did not start.');
        }
    }

    /**
     * @return iterable<string, array{HttpClientInterface}>
     */
    public static function clients(): iterable
    {
        if (function_exists('curl_init')) {
            yield 'curl' => [new CurlClient()];
        }
        yield 'streams' => [new StreamClient()];
    }

    #[DataProvider('clients')]
    public function test_the_response_body_has_a_size_cap(HttpClientInterface $client): void
    {
        $response = $client->post(self::$url . '/big', [], '{}', 5.0, 1.0);

        self::assertSame(202, $response->status);
        self::assertSame(HttpResponse::MAX_BODY_BYTES, strlen($response->body));
    }

    #[DataProvider('clients')]
    public function test_a_slow_answer_stops_at_the_timeout(HttpClientInterface $client): void
    {
        $started = microtime(true);
        try {
            $client->post(self::$url . '/slow', [], '{}', 1.0, 1.0);
            self::fail('The client waited for the slow answer.');
        } catch (NetworkException) {
            self::assertLessThan(2.5, microtime(true) - $started);
        }
    }
}
