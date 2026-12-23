<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\Client;
use Mothtrap\Deploy;
use Mothtrap\Http\HttpResponse;
use Mothtrap\Http\NetworkException;
use Mothtrap\Options;
use Mothtrap\SdkLogger;
use Mothtrap\Tests\Support\FakeHttpClient;
use Mothtrap\Tests\Support\TestClock;
use Mothtrap\Time;
use Mothtrap\Transport\LossLog;
use Mothtrap\Transport\MemoryStateStore;
use Mothtrap\Transport\SendState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The log lines about lost events. Each client is one process of the CLI. The
 * clients share the state store.
 */
final class LossLogTest extends TestCase
{
    private const KEY = 'mts_0123456789abcdef0123456789abcdef';

    private TestClock $clock;

    private FakeHttpClient $http;

    private MemoryStateStore $store;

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
            'key' => self::KEY,
            'release' => null,
            'project_root' => null,
            'http_client' => $this->http,
            'state_store' => $this->store,
            'mode' => 'worker',
            'logger' => function (string $message): void {
                $this->logged[] = $message;
            },
        ]));
    }

    private static function capture(Client $client, int $count = 1): void
    {
        for ($i = 0; $i < $count; $i++) {
            $client->captureMessage('x');
        }
    }

    /**
     * @return list<string>
     */
    private function newLines(): array
    {
        $lines = $this->logged;
        $this->logged = [];

        return $lines;
    }

    /**
     * @param  list<string>  $parts
     */
    private function assertOneLine(array $parts): void
    {
        $lines = $this->newLines();
        self::assertCount(1, $lines, implode("\n", $lines));
        foreach ($parts as $part) {
            self::assertStringContainsString($part, $lines[0]);
        }
    }

    /**
     * @return iterable<string, array{HttpResponse|NetworkException, list<string>, list<string>}>
     */
    public static function waits(): iterable
    {
        yield 'network error' => [
            new NetworkException('Connection refused'),
            ['Outage pause of 60 seconds for errors.example.com', 'Connection refused', 'This send lost 3 events'],
            ['outage pause', 'Connection refused', 'until 2026-12-16 10:01:00 UTC'],
        ];
        yield 'refusal' => [
            FakeHttpClient::error(401, 'invalid_key'),
            ['errors.example.com', '401 invalid_key', 'sends nothing more for 10 minutes', 'This send lost 3 events'],
            ['refusal', 'invalid_key', 'until 2026-12-16 10:10:00 UTC'],
        ];
        yield '429' => [
            FakeHttpClient::error(429, 'rate_limited', ['Retry-After' => '7200']),
            ['Rate limit of errors.example.com for 7200 seconds', 'This send lost 3 events'],
            ['rate limit', 'until 2026-12-16 12:00:00 UTC'],
        ];
        yield '429 with types' => [
            FakeHttpClient::error(429, 'rate_limited', ['Mothtrap-Rate-Limits' => '86400:event:project']),
            ['Rate limit of errors.example.com for 86400 seconds', 'items of the type event', 'This send lost 3 events'],
            ['rate limit', 'until 2026-12-17 10:00:00 UTC'],
        ];
        yield 'an accepted batch with a rate limit' => [
            new HttpResponse(202, ['Mothtrap-Rate-Limits' => '30:event:project'], '{"items":[]}'),
            ['Rate limit of errors.example.com for 30 seconds', 'items of the type event'],
            ['rate limit', 'until 2026-12-16 10:00:30 UTC'],
        ];
    }

    /**
     * @param  list<string>  $first
     * @param  list<string>  $later
     */
    #[DataProvider('waits')]
    public function test_each_process_writes_one_line_for_a_wait(HttpResponse|NetworkException $answer, array $first, array $later): void
    {
        $this->clock->now = (float) gmmktime(10, 0, 0, 12, 16, 2026);
        $this->http->queue($answer);
        $client = $this->client();
        self::capture($client, 3);
        $client->flush();
        $this->assertOneLine($first);

        // The process that has the line writes no line for each drop.
        self::capture($client, 5);
        $client->flush();
        self::assertSame([], $this->newLines());

        // Another process, for example the next run of a cron job, has its own output.
        $cron = $this->client();
        self::capture($cron, 4);
        $this->assertOneLine([...$later, 'This process drops its events', 'errors.example.com']);
        $cron->end();
        $this->assertOneLine(['This process ends. It dropped 4 events']);
        $cron->end();
        self::assertSame([], $this->newLines());
        self::assertCount(1, $this->http->requests);
    }

    public function test_one_dropped_event_gives_one_line(): void
    {
        $this->client()->state()->startPause(0.0, 'a cause');
        $cron = $this->client();
        self::capture($cron);
        $cron->flush();
        $cron->end();

        $this->assertOneLine(['a cause']);
    }

    /**
     * @return iterable<string, array{HttpResponse|NetworkException}>
     */
    public static function refusals(): iterable
    {
        yield 'network error' => [new NetworkException('down')];
        yield 'refusal' => [FakeHttpClient::error(401, 'invalid_key')];
        yield 'rate limit' => [FakeHttpClient::error(429, 'rate_limited', ['Retry-After' => '300'])];
    }

    /**
     * A flush has batches of 100 events, and it stops at the first failure.
     */
    #[DataProvider('refusals')]
    public function test_the_log_counts_each_lost_event_one_time(HttpResponse|NetworkException $answer): void
    {
        $this->http->queue($answer);
        $client = $this->client();
        $client->holdAutoFlush();
        self::capture($client, 450);
        $client->flush();
        $this->assertOneLine(['This send lost 450 events']);
        self::assertSame(['event' => 350], $client->state()->dropped());
        $client->end();
        self::assertSame([], $this->newLines());

        self::capture($client, 2);
        $client->end();
        $this->assertOneLine(['This process ends. It dropped 2 events']);
    }

    public function test_a_failed_send_of_two_processes_gives_the_loss_of_each_one(): void
    {
        // The two processes send before one of them sees the pause.
        [$first, $second] = [$this->client(), $this->client()];
        $log = new LossLog($second->state(), $second->logger(), 'errors.example.com', true);
        $this->http->queue(new NetworkException('down'));
        self::capture($first, 2);
        $first->flush();
        $this->assertOneLine(['This send lost 2 events']);

        $log->pause($second->state()->startPause(), 'down', 7);
        $this->assertOneLine(['This process drops its events', 'This send lost 7 events']);
    }

    public function test_the_processes_that_get_a_refusal_at_the_same_time_write_one_line(): void
    {
        [$first, $second] = [$this->client()->state(), $this->client()->state()];
        $answers = [$first->disable('invalid_key'), $second->disable('invalid_key')];

        self::assertSame([true, false], $answers);
        $log = new LossLog($second, $this->client()->logger(), 'errors.example.com', true);
        $log->turnOff(false, 'The server refused the batch.', 7);
        $this->assertOneLine(['This process drops its events', 'invalid_key', 'This send lost 7 events']);
    }

    #[RequiresPhpExtension('pcntl')]
    public function test_a_child_process_does_not_report_the_drops_of_its_parent(): void
    {
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/Fixtures/fork-drops.php'));
        $lines = explode("\n", trim($output));

        self::assertCount(4, $lines, $output);
        self::assertStringStartsWith('parent: [mothtrap] This process drops its events', $lines[0]);
        self::assertStringStartsWith('child: [mothtrap] This process drops its events', $lines[1]);
        self::assertStringContainsString('child: [mothtrap] This process ends. It dropped 2 events', $lines[2]);
        self::assertStringContainsString('parent: [mothtrap] This process ends. It dropped 5 events', $lines[3]);
    }

    public function test_a_second_refusal_of_a_worker_has_its_own_line(): void
    {
        $client = $this->client();
        for ($i = 0; $i < 2; $i++) {
            $this->http->queue(FakeHttpClient::error(401, 'invalid_key'));
            self::capture($client);
            $client->flush();
            $this->assertOneLine(['401 invalid_key', 'This send lost 1 event.']);
            $this->clock->forward(SendState::TURN_OFF_SECONDS + 1);
        }
    }

    public function test_the_web_requests_write_one_line_together(): void
    {
        $state = $this->client()->state();
        $log = new LossLog($state, $this->client()->logger(), 'errors.example.com', false);
        $log->pause($state->startPause(0.0, 'down'), 'down', 1);
        $this->assertOneLine(['Outage pause']);

        $next = $this->client()->state();
        $other = new LossLog($next, $this->client()->logger(), 'errors.example.com', false);
        $next->countDropped('event', 5);
        $other->dropped('event');
        $other->end();
        self::assertSame([], $this->newLines());
    }

    public function test_the_recovery_line_has_only_the_drops_of_the_wait(): void
    {
        $client = $this->client(['max_buffer_items' => 10]);
        $client->holdAutoFlush();
        self::capture($client, 15);
        self::assertCount(1, $this->newLines(), 'The first drop of a full buffer.');
        $client->flush();
        $this->assertOneLine(['The buffer was full, so this process dropped 5 events']);

        $this->http->queue(new NetworkException('down'));
        self::capture($client);
        $client->flush();
        self::capture($client, 3);
        $this->clock->forward(61);
        self::capture($client, 12);
        $client->flush();
        $lines = $this->newLines();

        self::assertCount(3, $lines, implode("\n", $lines));
        self::assertStringContainsString('Outage pause', $lines[0]);
        self::assertStringContainsString('sends events to errors.example.com again. This process dropped 3 events before.', $lines[1]);
        self::assertStringContainsString('dropped 2 events', $lines[2]);
        $client->end();
        self::assertSame([], $this->newLines());
    }

    public function test_a_second_outage_has_its_own_lines(): void
    {
        $client = $this->client();
        $other = $this->client();
        for ($outage = 0; $outage < 2; $outage++) {
            $this->http->queue(new NetworkException('down'));
            self::capture($other);
            $other->flush();
            self::capture($client);
            $this->clock->forward(61);
            self::capture($client);
            $client->flush();
            $lines = $this->newLines();
            self::assertCount(3, $lines, implode("\n", $lines));
            self::assertStringContainsString('This process drops its events', $lines[1]);
            self::assertStringContainsString('again', $lines[2]);
            $this->clock->forward(10);
        }
    }

    public function test_the_events_from_before_a_pause_of_another_process_are_dropped(): void
    {
        $worker = $this->client();
        self::capture($worker, 2);
        $this->clock->forward(1);
        $this->http->queue(new NetworkException('down'));
        $other = $this->client();
        self::capture($other);
        $other->flush();
        $this->clock->forward(61);
        // The other process sends the probe, and the server is back.
        self::capture($other);
        $other->flush();
        $this->newLines();
        $this->clock->forward(2);
        self::capture($worker);
        $worker->flush();

        self::assertCount(3, $this->http->requests);
        self::assertCount(1, $this->http->items(2));
        self::assertSame(['event' => 2], $worker->state()->dropped());
        $this->assertOneLine(['This process dropped 2 events before']);
    }

    public function test_a_clock_that_goes_back_does_not_make_the_new_events_old(): void
    {
        $this->http->queue(new NetworkException('down'));
        $client = $this->client();
        self::capture($client);
        $client->flush();
        $this->clock->forward(61);
        self::capture($client);
        $client->flush();
        $this->clock->forward(-7200);
        self::capture($client);
        $client->flush();

        self::assertCount(3, $this->http->requests);
    }

    public function test_the_key_is_not_in_a_line(): void
    {
        $this->http->queue(new NetworkException('bad header Authorization: Bearer ' . self::KEY));
        $client = $this->client();
        self::capture($client);
        $results = $client->flush();
        $client->logger()->error('An error text with ' . self::KEY);
        $lines = implode("\n", $this->newLines());

        self::assertStringContainsString('[Filtered]', $lines);
        self::assertStringNotContainsString(self::KEY, $lines);
        self::assertStringNotContainsString(self::KEY, (string) $results[0]->message);
    }

    public function test_a_key_with_a_control_character_or_a_space_turns_the_sdk_off(): void
    {
        foreach (["\r\nX-Header: 1", "\n", "\0", ' ', "\t", "\x7f"] as $part) {
            $key = 'mts_0123456789abcdef' . $part . '0123456789abcdef';
            $client = $this->client(['key' => $key]);
            self::capture($client);
            $client->flush();
            $deploy = $client->deploy(new Deploy('a@1', 'production'));

            self::assertFalse($client->isEnabled());
            self::assertSame('malformed_key', $deploy->code);
            self::assertStringContainsString('control character', $deploy->message);
            $this->assertOneLine(['The key has a space or a control character', 'The SDK is off']);
        }
        self::assertSame([], $this->http->requests);

        // The space around a key, for example in a .env file, does no harm.
        self::assertTrue($this->client(['key' => ' ' . self::KEY . "\n"])->isEnabled());
    }

    public function test_two_apps_of_one_user_each_write_their_setup_problem(): void
    {
        $write = function (string $message): void {
            $this->logged[] = $message;
        };
        foreach (['/srv/one', '/srv/one', '/srv/two'] as $app) {
            (new SdkLogger($write, new SendState($this->store), $app))->setup('The SDK has no URL.');
        }

        self::assertCount(2, $this->logged);
    }
}
