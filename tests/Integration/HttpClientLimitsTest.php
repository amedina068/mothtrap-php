<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Integration;

use Mothtrap\Client;
use Mothtrap\Http\CurlClient;
use Mothtrap\Http\HttpClientInterface;
use Mothtrap\Http\HttpResponse;
use Mothtrap\Http\NetworkException;
use Mothtrap\Http\StreamClient;
use Mothtrap\Options;
use Mothtrap\Transport\MemoryStateStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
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

    /** @var resource|null */
    private static $rawServer = null;

    private static string $rawUrl = '';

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
        if (is_resource(self::$rawServer)) {
            proc_terminate(self::$rawServer);
        }
        self::$server = self::$rawServer = null;
    }

    private static function rawUrl(): string
    {
        if (self::$rawServer === null) {
            $process = proc_open([PHP_BINARY, __DIR__ . '/scripts/raw-server.php'], [1 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            self::$rawServer = $process;
            self::$rawUrl = 'http://' . trim((string) fgets($pipes[1]));
        }

        return self::$rawUrl;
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
        self::assertTrue($response->truncated);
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

    #[RequiresPhpExtension('curl')]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function test_a_process_can_fork_after_a_failed_request(): void
    {
        $script = dirname(__DIR__) . '/Fixtures/fork-after-failure.php';

        self::assertSame("network_error\nthe child ended\n", shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' http://127.0.0.1:1'));
    }

    #[RequiresPhpExtension('curl')]
    public function test_a_process_that_can_fork_does_not_keep_a_curl_handle(): void
    {
        $http = new CurlClient(false);
        $client = new Client(new Options([
            'url' => 'http://127.0.0.1:1',
            'key' => 'mts_0123456789abcdef0123456789abcdef',
            'http_client' => $http,
            'state_store' => new MemoryStateStore(),
            'release' => null,
            'logger' => static fn(string $message) => null,
        ]));
        $client->captureMessage('x');
        self::assertSame('network_error', $client->flush()[0]->code);

        self::assertNull((new \ReflectionProperty($http, 'kept'))->getValue($http));
    }

    /**
     * @return iterable<string, array{HttpClientInterface, string}>
     */
    public static function badAnswers(): iterable
    {
        foreach (self::clients() as $name => [$client]) {
            yield $name . ' with slow headers' => [$client, '/slow-headers'];
            yield $name . ' with headers that never end' => [$client, '/endless-headers'];
            yield $name . ' with an answer that is not HTTP' => [$client, '/garbage'];
        }
    }

    #[DataProvider('badAnswers')]
    public function test_a_bad_answer_is_a_network_error_with_a_limit(HttpClientInterface $client, string $path): void
    {
        $memory = memory_get_usage();
        memory_reset_peak_usage();
        $started = microtime(true);
        try {
            $client->post(self::rawUrl() . $path, [], '{}', 1.0, 1.0);
            self::fail('The client accepted the answer.');
        } catch (NetworkException) {
            self::assertLessThan(4.0, microtime(true) - $started);
            self::assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $memory);
        }
    }

    #[DataProvider('clients')]
    public function test_a_body_that_never_ends_stops_at_the_size_cap(HttpClientInterface $client): void
    {
        foreach (['/endless-body', '/endless-chunks'] as $path) {
            $response = $client->post(self::rawUrl() . $path, [], '{}', 2.0, 1.0);

            self::assertTrue($response->truncated);
            self::assertNull($response->json());
            self::assertLessThanOrEqual(HttpResponse::MAX_BODY_BYTES, strlen($response->body));
        }
    }

    #[DataProvider('clients')]
    public function test_the_client_does_not_follow_a_redirect(HttpClientInterface $client): void
    {
        $response = $client->post(self::rawUrl() . '/redirect', [], '{}', 2.0, 1.0);
        self::assertSame(307, $response->status);
        self::assertSame('/target', $response->header('Location'));

        self::assertNotContains('/target', $client->post(self::rawUrl() . '/paths', [], '{}', 2.0, 1.0)->json() ?? []);
    }

    #[DataProvider('clients')]
    public function test_the_client_reads_chunks_after_an_early_answer(HttpClientInterface $client): void
    {
        $response = $client->post(self::rawUrl() . '/early', [], '{}', 2.0, 1.0);

        self::assertSame(202, $response->status);
        self::assertSame(['items' => []], $response->json());
        self::assertFalse($response->truncated);
    }

    #[DataProvider('clients')]
    public function test_the_client_works_again_after_a_failed_request(HttpClientInterface $client): void
    {
        $clients = function_exists('curl_init') ? [$client, new CurlClient(false)] : [$client];
        foreach ($clients as $client) {
            for ($i = 0; $i < 2; $i++) {
                try {
                    $client->post('http://127.0.0.1:1/', [], '{}', 1.0, 1.0);
                    self::fail('The port 1 answered.');
                } catch (NetworkException) {
                    self::assertSame(202, $client->post(self::rawUrl() . '/early', [], '{}', 2.0, 1.0)->status);
                }
            }
        }
    }
}
