<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\Client;
use Mothtrap\Deploy;
use Mothtrap\Http\HttpClientInterface;
use Mothtrap\Http\HttpResponse;
use Mothtrap\Http\NetworkException;
use Mothtrap\Options;
use Mothtrap\Tests\Fixtures\CountingCollection;
use Mothtrap\Tests\Support\BrokenStateStore;
use Mothtrap\Tests\Support\CountingStateStore;
use Mothtrap\Tests\Support\FakeHttpClient;
use Mothtrap\Tests\Support\TestClock;
use Mothtrap\Time;
use Mothtrap\Transport\AtomicStateStoreInterface;
use Mothtrap\Transport\FileStateStore;
use Mothtrap\Transport\MemoryStateStore;
use Mothtrap\Transport\SendState;
use Mothtrap\Transport\StateStoreInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The outage pause and the time limit of the app path (PROTOCOL.md, section
 * 7). Two clients with one store act as two PHP processes.
 */
final class OutagePauseTest extends TestCase
{
    private TestClock $clock;

    private FakeHttpClient $http;

    private StateStoreInterface $store;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->clock = TestClock::start();
        $this->http = new FakeHttpClient();
        $this->store = new MemoryStateStore();
    }

    protected function tearDown(): void
    {
        Time::useClock(null);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function client(array $options = []): Client
    {
        return new Client(new Options($options + [
            'url' => 'https://errors.example.com',
            'key' => 'mts_0123456789abcdef0123456789abcdef',
            'release' => null,
            'project_root' => null,
            'http_client' => $this->http,
            'state_store' => $this->store,
            'mode' => 'request',
            'logger' => function (string $message): void {
                $this->logged[] = $message;
            },
        ]));
    }

    private static function send(Client $client, string $message = 'x', int $count = 1): void
    {
        for ($i = 0; $i < $count; $i++) {
            $client->captureMessage($message);
        }
        $client->flush();
    }

    /**
     * @return iterable<string, array{HttpResponse|NetworkException, string}>
     */
    public static function outages(): iterable
    {
        $html = '<html>Proxy</html>';
        yield 'network error' => [new NetworkException('Connection refused'), 'network error, Connection refused'];
        yield '408' => [FakeHttpClient::error(408, 'body_timeout'), 'answered 408 body_timeout'];
        yield '500' => [FakeHttpClient::error(500, 'internal_error'), 'answered 500 internal_error'];
        yield '503 with Retry-After 0' => [FakeHttpClient::error(503, 'cannot_store', ['Retry-After' => '0']), 'answered 503 cannot_store'];
        yield '522 of a proxy' => [new HttpResponse(522, [], $html), 'answered 522'];
        yield '200 with HTML' => [new HttpResponse(200, [], $html), 'the answer 200 is not from Mothtrap'];
        yield '202 with other JSON' => [new HttpResponse(202, [], '{"ok":true}'), 'the answer 202 is not from Mothtrap'];
        yield 'an answer that is too large' => [new HttpResponse(202, [], '{"items":[]}', true), 'the answer 202 is not from Mothtrap'];
        yield 'a redirect' => [new HttpResponse(302, ['Location' => 'https://login.example.com/?token=abc'], $html), 'a redirect to login.example.com'];
        yield '403 with HTML' => [new HttpResponse(403, [], $html), 'the answer 403 has no Mothtrap error code'];
        yield '404 with HTML' => [new HttpResponse(404, [], $html), 'the URL is wrong'];
    }

    #[DataProvider('outages')]
    public function test_a_failed_send_stops_the_flush_and_starts_a_pause(HttpResponse|NetworkException $answer, string $cause): void
    {
        $this->http->queue($answer);
        $client = $this->client(['mode' => 'worker', 'max_buffer_items' => 1000]);
        $client->holdAutoFlush();
        self::send($client, 'first', 250);
        self::send($client, 'paused', 250);

        self::assertCount(1, $this->http->requests);
        self::assertSame(['event' => 150 + 250], $client->state()->dropped());
        self::assertNull($client->state()->disabledReason());
        self::assertCount(1, $this->logged);
        self::assertStringContainsString('Outage pause of 60 seconds for errors.example.com', $this->logged[0]);
        self::assertStringContainsString($cause, $this->logged[0]);
        self::assertStringContainsString('drops the events', $this->logged[0]);
        self::assertStringNotContainsString('mts_', $this->logged[0]);
        self::assertStringNotContainsString('token', $this->logged[0]);
    }

    public function test_the_other_processes_obey_the_pause(): void
    {
        $this->http->queue(new NetworkException('Connection refused'), new NetworkException('Connection refused'));
        [$first, $second, $late] = [$this->client(), $this->client(), $this->client()];
        // The two processes have an event before the pause starts.
        $first->captureMessage('x');
        $second->captureMessage('x');
        $first->flush();
        $second->flush();
        self::send($late);

        self::assertCount(1, $this->http->requests);
        self::assertSame(['event' => 1], $second->state()->dropped());
    }

    public function test_one_process_sends_the_probe_after_the_pause(): void
    {
        $this->http->queue(new NetworkException('down'));
        self::send($this->client());
        $this->clock->forward(60.1);
        $probe = $this->client();
        $other = $this->client();
        $http = new class ($other, $this->http) implements HttpClientInterface {
            public function __construct(private readonly Client $other, private readonly FakeHttpClient $http) {}

            public function post(string $url, array $headers, string $body, float $timeout, float $connectTimeout): HttpResponse
            {
                // The other process sends while the probe has no answer.
                $this->other->captureMessage('while the probe runs');
                $this->other->flush();

                return $this->http->post($url, $headers, $body, $timeout, $connectTimeout);
            }
        };
        $probe = $this->client(['http_client' => $http]);
        $this->http->queue(FakeHttpClient::error(503, 'cannot_store'));
        self::send($probe, 'probe', 150);

        self::assertCount(2, $this->http->requests, 'The first send and one probe.');
        self::assertSame(['event' => 1], $other->state()->dropped());

        // The probe failed, so a new full pause starts at once.
        $this->clock->forward(59);
        self::send($this->client());
        self::assertCount(2, $this->http->requests);
        self::assertCount(2, array_filter($this->logged, static fn(string $line): bool => str_contains($line, 'Outage pause of')));

        $this->clock->forward(2);
        self::send($this->client(), 'probe that succeeds');
        self::send($other);
        self::send($this->client());
        self::assertCount(5, $this->http->requests, 'After a good probe, each process sends.');
    }

    public function test_a_rate_limit_is_an_answer_so_the_probe_ends_the_pause(): void
    {
        $this->http->queue(new NetworkException('down'), FakeHttpClient::error(429, 'rate_limited', ['Retry-After' => '5']));
        $client = $this->client();
        self::send($client);
        $this->clock->forward(61);
        self::send($client);
        $this->clock->forward(6);
        self::send($client);
        self::send($client);

        self::assertCount(4, $this->http->requests);
    }

    public function test_another_process_can_probe_when_the_probe_has_no_result(): void
    {
        $this->http->queue(new NetworkException('down'));
        self::send($this->client());
        $this->clock->forward(61);
        // This process ends after the claim, for example with a fatal error.
        self::assertTrue($this->client()->state()->startSend());

        $this->clock->forward(14);
        self::assertFalse($this->client()->state()->startSend());
        $this->clock->forward(2);
        self::assertTrue($this->client()->state()->startSend());
    }

    /**
     * @return iterable<string, array{HttpResponse, int}>
     */
    public static function waits(): iterable
    {
        yield 'a shorter Retry-After' => [FakeHttpClient::error(503, 'cannot_store', ['Retry-After' => '5']), 60];
        yield 'a longer Retry-After' => [FakeHttpClient::error(503, 'cannot_store', ['Retry-After' => '120']), 120];
        yield 'a negative Retry-After' => [FakeHttpClient::error(503, 'cannot_store', ['Retry-After' => '-1']), 60];
        yield 'a proxy that asks for a year' => [new HttpResponse(503, ['Retry-After' => '31536000'], '<html>'), 3600];
        yield 'Mothtrap that asks for two hours' => [FakeHttpClient::error(503, 'cannot_store', ['Retry-After' => '7200']), 7200];
    }

    #[DataProvider('waits')]
    public function test_the_longer_wait_wins(HttpResponse $answer, int $seconds): void
    {
        $this->http->queue($answer);
        $client = $this->client();
        self::send($client);
        $this->clock->forward($seconds - 1);
        self::assertTrue($client->state()->isPaused());
        self::assertTrue($this->client()->state()->isPaused());
        $this->clock->forward(2);
        self::assertFalse($client->state()->isPaused());
        self::assertFalse($this->client()->state()->isPaused());
    }

    public function test_a_second_start_never_makes_a_pause_shorter(): void
    {
        $long = $this->client()->state();
        $short = $this->client()->state();
        self::assertSame(60.0, $short->startPause());
        $this->clock->forward(1);
        self::assertNull($long->startPause(600.0));
        self::assertNull($short->startPause());

        $this->clock->forward(598);
        self::assertTrue($this->client()->state()->isPaused());
    }

    public function test_one_of_the_processes_that_fail_at_the_same_time_writes_the_log_line(): void
    {
        // Each process reads the pause before another process writes it.
        $store = new class implements AtomicStateStoreInterface {
            private MemoryStateStore $store;

            public function __construct()
            {
                $this->store = new MemoryStateStore();
            }

            public function get(string $key): mixed
            {
                return str_ends_with($key, 'outage') ? null : $this->store->get($key);
            }

            public function set(string $key, mixed $value, int $ttlSeconds): void
            {
                $this->store->set($key, $value, $ttlSeconds);
            }

            public function add(string $key, mixed $value, int $ttlSeconds): bool
            {
                return $this->store->add($key, $value, $ttlSeconds);
            }
        };
        $starts = [];
        for ($process = 0; $process < 5; $process++) {
            $starts[] = (new SendState($store))->startPause();
        }

        self::assertSame([60.0, null, null, null, null], $starts);
    }

    public function test_a_system_clock_that_goes_back_does_not_make_the_pause_longer(): void
    {
        $this->http->queue(new NetworkException('down'));
        self::send($this->client());
        $this->clock->forward(-7200);

        self::send($this->client());
        self::assertCount(2, $this->http->requests);
    }

    public function test_the_length_of_the_pause_is_an_option(): void
    {
        $this->http->queue(new NetworkException('down'));
        $client = $this->client(['outage_pause' => 2]);
        self::send($client);
        self::assertStringContainsString('Outage pause of 2 seconds', $this->logged[0]);
        $this->clock->forward(2.5);
        self::send($client);

        self::assertCount(2, $this->http->requests);
    }

    public function test_a_slow_server_starts_a_pause_also_when_it_accepts(): void
    {
        $client = $this->client(['http_client' => $this->slow(1.4), 'max_buffer_items' => 1000]);
        self::send($client, 'x', 150);
        self::send($client);

        self::assertCount(1, $this->http->requests);
        self::assertCount(1, $this->logged);
        self::assertStringContainsString('the server is slow, one send took 1.4 seconds', $this->logged[0]);
        self::assertStringContainsString('Outage pause of 60 seconds for errors.example.com', $this->logged[0]);
    }

    public function test_all_the_batches_of_a_flush_have_one_time_limit(): void
    {
        $client = $this->client(['http_client' => $this->slow(0.4), 'max_buffer_items' => 1000]);
        self::send($client, 'x', 450);

        $timeouts = array_column($this->http->requests, 'timeout');
        self::assertEqualsWithDelta([2.0, 1.6, 1.2], $timeouts, 0.001);
        self::assertEqualsWithDelta([1.0, 1.0, 1.0], array_column($this->http->requests, 'connect_timeout'), 0.001);
        self::assertSame(['event' => 150], $client->state()->dropped());
    }

    public function test_the_halves_of_a_413_use_the_time_limit_of_the_flush(): void
    {
        $this->http->queue(FakeHttpClient::error(413, 'body_too_large'), new NetworkException('timed out'));
        $client = $this->client(['http_client' => $this->slow(0.3)]);
        self::send($client, 'x', 5);

        // The first half fails, so the pause starts and the second half does not go out.
        self::assertCount(2, $this->http->requests);
        self::assertEqualsWithDelta(1.7, $this->http->requests[1]['timeout'], 0.001);
        self::assertSame(['event' => 2], $client->state()->dropped());
        self::assertTrue($client->state()->isPaused());
    }

    public function test_a_longer_timeout_option_does_not_change_the_limit(): void
    {
        $client = $this->client(['timeout' => 30, 'connect_timeout' => 10]);
        self::send($client);

        self::assertSame(2.0, $this->http->requests[0]['timeout']);
        self::assertSame(1.0, $this->http->requests[0]['connect_timeout']);
    }

    /**
     * An HTTP client that needs some time for each request.
     */
    private function slow(float $seconds): HttpClientInterface
    {
        return new class ($this->http, $this->clock, $seconds) implements HttpClientInterface {
            public function __construct(private readonly FakeHttpClient $http, private readonly TestClock $clock, private readonly float $seconds) {}

            public function post(string $url, array $headers, string $body, float $timeout, float $connectTimeout): HttpResponse
            {
                $this->clock->forward($this->seconds);

                return $this->http->post($url, $headers, $body, $timeout, $connectTimeout);
            }
        };
    }

    /**
     * @return iterable<string, array{callable(Client): void}>
     */
    public static function reasonsToDrop(): iterable
    {
        yield 'pause' => [static fn(Client $client) => $client->state()->startPause()];
        yield 'turned off' => [static fn(Client $client) => $client->state()->disable('invalid_key')];
        yield 'rate limit' => [static fn(Client $client) => $client->state()->block(['event'], 30)];
        yield 'full buffer' => [static function (Client $client): void {
            $client->holdAutoFlush();
            $client->captureMessage('fills the buffer');
        }];
    }

    /**
     * @param  callable(Client): void  $stop
     */
    #[DataProvider('reasonsToDrop')]
    public function test_an_event_that_the_sdk_must_drop_is_not_built(callable $stop): void
    {
        $client = $this->client(['mode' => 'worker', 'max_buffer_items' => 1]);
        $stop($client);
        $collection = new CountingCollection(['a']);
        $client->getScope()->setExtra('items', $collection);

        self::assertNull($client->captureMessage('x'));
        self::assertNull($client->captureException(new \RuntimeException('x')));
        self::assertSame(0, $collection->serialized);
        self::assertSame(['event' => 2], $client->state()->dropped());
    }

    public function test_a_healthy_process_with_no_event_never_calls_the_store(): void
    {
        $store = new CountingStateStore();
        $client = new Client(new Options(['url' => 'https://errors.example.com', 'key' => 'mts_0123456789abcdef0123456789abcdef', 'http_client' => new FakeHttpClient(), 'state_store' => $store]));
        $client->addBreadcrumb('a step');
        $client->withScope(static fn() => $client->pushScope());
        $client->popScope();
        $client->holdAutoFlush();
        $client->releaseAutoFlush();
        $client->flush();
        $client->reset();
        $client->end();

        self::assertSame([], $store->calls);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function causes(): iterable
    {
        yield 'Latin-1' => ["Connexion refus\xE9e"];
        yield 'a cut inside a character' => ['x' . str_repeat("\u{E9}", 400)];
    }

    #[DataProvider('causes')]
    public function test_a_cause_that_is_not_utf_8_does_not_stop_the_shared_pause(string $cause): void
    {
        $folder = sys_get_temp_dir() . '/mothtrap-test-' . bin2hex(random_bytes(8));
        mkdir($folder, 0o700);
        try {
            (new SendState(new FileStateStore($folder)))->startPause(0.0, $cause);
            $wait = (new SendState(new FileStateStore($folder)))->waitFor('event');
        } finally {
            foreach (glob($folder . '/*/*') ?: [] as $file) {
                unlink($file);
            }
            array_map(rmdir(...), glob($folder . '/*') ?: []);
            rmdir($folder);
        }

        self::assertSame('outage pause', $wait['kind'] ?? null);
        self::assertStringStartsWith(substr($cause, 0, 10), $wait['cause']);
    }

    public function test_a_loop_of_events_reads_the_store_a_few_times_only(): void
    {
        $this->store = $store = new class implements StateStoreInterface {
            public int $calls = 0;

            public function get(string $key): mixed
            {
                $this->calls++;

                return null;
            }

            public function set(string $key, mixed $value, int $ttlSeconds): void
            {
                $this->calls++;
            }
        };
        $client = $this->client();
        self::send($client, 'x', 400);

        self::assertLessThan(10, $store->calls);
    }

    public function test_a_store_that_is_down_costs_one_call_and_the_pause_stays_in_the_memory(): void
    {
        $this->store = $store = new BrokenStateStore();
        $this->http->queue(new NetworkException('down'));
        $client = $this->client();
        self::send($client);
        self::send($client, 'x', 50);

        self::assertCount(1, $this->http->requests);
        self::assertSame(1, $store->calls);

        // The memory also has the probe and the end of the pause.
        $this->clock->forward(61);
        self::send($client);
        self::send($client);
        self::assertCount(3, $this->http->requests);
    }

    public function test_a_slow_store_costs_one_call(): void
    {
        $this->store = $store = new class ($this->clock) implements StateStoreInterface {
            public int $calls = 0;

            public function __construct(private readonly TestClock $clock) {}

            public function get(string $key): mixed
            {
                $this->calls++;
                $this->clock->forward(0.5);

                return null;
            }

            public function set(string $key, mixed $value, int $ttlSeconds): void
            {
                $this->get($key);
            }
        };
        $client = $this->client();
        self::send($client, 'x', 100);

        self::assertSame(1, $store->calls);
        self::assertCount(1, $this->http->requests);
    }

    public function test_a_store_that_keeps_nothing_does_not_stop_the_sdk_for_ever(): void
    {
        $this->store = new class implements AtomicStateStoreInterface {
            public function get(string $key): mixed
            {
                return null;
            }

            public function set(string $key, mixed $value, int $ttlSeconds): void {}

            public function add(string $key, mixed $value, int $ttlSeconds): bool
            {
                return false;
            }
        };
        $this->http->queue(new NetworkException('down'));
        $client = $this->client();
        self::send($client);
        self::send($client);
        self::assertCount(1, $this->http->requests);
        $this->clock->forward(61);
        self::send($client);

        self::assertCount(2, $this->http->requests);
    }

    public function test_a_log_line_that_comes_back_to_the_sdk_makes_no_event(): void
    {
        $client = null;
        $client = $this->client(['logger' => static function (string $message) use (&$client): void {
            $client?->captureMessage($message);
        }]);
        $this->http->queue(new NetworkException('down'));
        self::send($client);

        self::assertSame(0, $client->pending());
    }

    public function test_a_deploy_ignores_the_pause_and_its_success_ends_the_pause(): void
    {
        $this->http->queue(new NetworkException('down'), new NetworkException('down'));
        $client = $this->client();
        self::send($client);

        self::assertSame('network_error', $client->deploy(new Deploy('a@1', 'production'))->code);
        self::assertTrue($client->state()->isPaused());
        self::assertTrue($client->deploy(new Deploy('a@1', 'production'))->ok());
        self::assertFalse($client->state()->isPaused());
    }

    public function test_a_failed_deploy_starts_no_pause_for_the_app(): void
    {
        $this->http->queue(new NetworkException('down'));
        $client = $this->client();

        self::assertSame('network_error', $client->deploy(new Deploy('a@1', 'production'))->code);
        self::assertFalse($client->state()->isPaused());
    }

    public function test_a_deploy_ignores_a_refusal_that_another_process_saw(): void
    {
        $this->client()->state()->disable('key_disabled');

        self::assertTrue($this->client()->deploy(new Deploy('a@1', 'production'))->ok());
    }

    public function test_a_slow_deploy_gives_a_warning(): void
    {
        $result = $this->client(['http_client' => $this->slow(1.5)])->deploy(new Deploy('a@1', 'production'));

        self::assertTrue($result->ok());
        self::assertStringContainsString('the answer took 1.5 seconds', $result->message);
        self::assertFalse($this->client()->state()->isPaused());
    }

    public function test_one_log_line_tells_the_drops_when_the_server_is_back(): void
    {
        $this->http->queue(new NetworkException('down'));
        $client = $this->client();
        self::send($client);
        self::send($client, 'x', 30);
        $this->clock->forward(61);
        self::send($client);
        self::send($client);

        self::assertCount(2, $this->logged);
        self::assertStringContainsString('dropped 30 events', $this->logged[1]);
    }

    public function test_the_retry_options_stay_valid_and_have_no_effect(): void
    {
        $this->http->queue(new NetworkException('down'));
        $client = $this->client(['mode' => 'worker', 'max_retries' => 3, 'max_retry_wait' => 10]);
        self::send($client);

        self::assertCount(1, $this->http->requests);
    }
}
