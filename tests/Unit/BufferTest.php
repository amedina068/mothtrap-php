<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\Client;
use Mothtrap\Options;
use Mothtrap\Scope;
use Mothtrap\SdkLogger;
use Mothtrap\Tests\Support\TestClock;
use Mothtrap\Time;
use Mothtrap\Transport\MemoryStateStore;
use Mothtrap\Transport\MemoryTransport;
use Mothtrap\Transport\SendState;
use Mothtrap\Transport\TransportInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The limits of the buffer and of the breadcrumbs, and the automatic send.
 */
final class BufferTest extends TestCase
{
    private MemoryTransport $transport;

    /** @var list<string> */
    private array $logged = [];

    protected function tearDown(): void
    {
        Time::useClock(null);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function client(array $options = []): Client
    {
        $this->transport = new MemoryTransport();

        return new Client(new Options($options + [
            'transport' => $this->transport,
            'release' => null,
            'project_root' => null,
            'mode' => 'worker',
            'logger' => function (string $message): void {
                $this->logged[] = $message;
            },
        ]));
    }

    public function test_a_full_buffer_drops_the_new_event(): void
    {
        $client = $this->client(['max_buffer_items' => 2]);
        $client->holdAutoFlush();
        foreach (['one', 'two', 'three', 'four'] as $message) {
            $client->captureMessage($message);
        }
        self::assertSame(2, $client->pending());
        self::assertSame(['event' => 2], $client->state()->dropped());
        self::assertCount(1, $this->logged);
        self::assertStringContainsString('The buffer is full', $this->logged[0]);

        $client->flush();
        $messages = array_map(static fn(array $event): string => $event['message']['formatted'], $this->transport->events());
        self::assertSame(['one', 'two'], $messages);
        self::assertNotNull($client->captureMessage('after the flush'));
    }

    public function test_the_buffer_has_a_limit_in_bytes(): void
    {
        $client = $this->client(['max_buffer_bytes' => 100_000]);
        $client->holdAutoFlush();
        for ($i = 0; $i < 50; $i++) {
            $client->captureMessage('x', fields: ['extra' => array_fill(0, 10, str_repeat('a b ', 250))]);
        }
        $client->flush();
        $bytes = strlen((string) json_encode($this->transport->batches));

        self::assertGreaterThan(50_000, $bytes);
        self::assertLessThan(110_000, $bytes);
        self::assertGreaterThan(30, $client->state()->dropped()['event']);
    }

    public function test_the_count_of_bytes_starts_again_after_each_send(): void
    {
        $client = $this->client(['max_buffer_bytes' => 20_000]);
        $client->holdAutoFlush();
        for ($i = 0; $i < 20; $i++) {
            self::assertNotNull($client->captureMessage('x', fields: ['extra' => array_fill(0, 10, str_repeat('a b ', 250))]));
            $client->flush();
        }
        self::assertCount(20, $this->transport->events());
    }

    public function test_the_hold_stops_the_automatic_send_only(): void
    {
        $clock = TestClock::start();
        $client = $this->client();
        $client->holdAutoFlush();
        $client->holdAutoFlush();
        $client->releaseAutoFlush();
        for ($i = 0; $i < 120; $i++) {
            $client->captureMessage('x');
            $clock->forward(1);
        }
        self::assertSame([], $this->transport->batches);
        self::assertSame(120, $client->pending());

        $client->flush();
        self::assertCount(120, $this->transport->events());

        $client->releaseAutoFlush();
        // One release too many has no effect on the next hold.
        $client->releaseAutoFlush();
        for ($i = 0; $i < 100; $i++) {
            $client->captureMessage('x');
        }
        self::assertSame(0, $client->pending());
    }

    /**
     * @return iterable<string, array{array<string, int>}>
     */
    public static function smallBuffers(): iterable
    {
        yield 'one item' => [['max_buffer_items' => 1]];
        yield 'fewer items than one send' => [['max_buffer_items' => 20]];
        yield 'fewer bytes than one send' => [['max_buffer_bytes' => 20_000]];
    }

    /**
     * @param  array<string, int>  $options
     */
    #[DataProvider('smallBuffers')]
    public function test_a_full_buffer_never_stops_the_automatic_send(array $options): void
    {
        $client = $this->client($options);
        for ($i = 0; $i < 300; $i++) {
            self::assertNotNull($client->captureMessage('x', fields: ['extra' => ['a' => str_repeat('a b ', 200)]]));
        }
        $client->flush();
        self::assertCount(300, $this->transport->events());

        // The same, when the buffer became full in a hold.
        $client->holdAutoFlush();
        for ($i = 0; $i < 300; $i++) {
            $client->captureMessage('x', fields: ['extra' => ['a' => str_repeat('a b ', 200)]]);
        }
        self::assertCount(300, $this->transport->events());
        $client->releaseAutoFlush();
        for ($i = 0; $i < 300; $i++) {
            self::assertNotNull($client->captureMessage('after the hold'));
        }
        $client->flush();
        $after = array_filter($this->transport->events(), static fn(array $event): bool => $event['message']['formatted'] === 'after the hold');
        self::assertCount(300, $after);
    }

    public function test_reset_ends_the_hold(): void
    {
        $client = $this->client();
        $client->holdAutoFlush();
        $client->reset();
        for ($i = 0; $i < 100; $i++) {
            $client->captureMessage('x');
        }

        self::assertSame(0, $client->pending());
    }

    public function test_a_capture_during_a_send_does_not_send_again(): void
    {
        $transport = new class implements TransportInterface {
            public ?Client $client = null;

            public int $sends = 0;

            public function send(array $items, array $sdk): array
            {
                $this->sends++;
                $this->client?->captureMessage('from the transport');
                $this->client?->flush();

                return [];
            }
        };
        $client = $this->client(['transport' => $transport]);
        $transport->client = $client;
        $client->captureMessage('x');
        $client->flush();

        self::assertSame(1, $transport->sends);
        self::assertSame(0, $client->pending());
    }

    public function test_the_sdk_works_again_after_a_fault_in_before_send(): void
    {
        $fault = static fn() => throw new \Error('bad hook');
        $client = $this->client(['before_send' => static function (array $event) use (&$fault): array {
            $fault();

            return $event;
        }]);
        self::assertNull($client->captureMessage('the hook throws'));
        $fault = static function () use (&$fault): void {
            array_map($fault, [1]);
        };
        if (PHP_VERSION_ID >= 80300) {
            // PHP 8.3 throws an Error at the end of the stack.
            self::assertNull($client->captureMessage('the hook has no end'));
        }
        $fault = static fn() => null;

        self::assertNotNull($client->captureMessage('normal'));
        $client->flush();
        self::assertCount(1, $this->transport->events());
    }

    public function test_the_sdk_works_when_a_fiber_stops_in_before_send(): void
    {
        $client = $this->client(['before_send' => static function (array $event): array {
            if (\Fiber::getCurrent() !== null) {
                \Fiber::suspend();
            }

            return $event;
        }]);
        $fiber = new \Fiber(static fn() => $client->captureMessage('in the fiber'));
        $fiber->start();

        self::assertNotNull($client->captureMessage('in the app'));
        $fiber->resume();
        self::assertNotNull($fiber->getReturn());
        self::assertSame(2, $client->pending());
    }

    public function test_the_sdk_works_when_a_fiber_stops_in_a_send(): void
    {
        $transport = new class implements TransportInterface {
            public int $sends = 0;

            public function send(array $items, array $sdk): array
            {
                $this->sends++;
                if (\Fiber::getCurrent() !== null) {
                    \Fiber::suspend();
                }

                return [];
            }
        };
        $client = $this->client(['transport' => $transport]);
        $client->captureMessage('in the fiber');
        $fiber = new \Fiber(static fn() => $client->flush());
        $fiber->start();

        self::assertNotNull($client->captureMessage('in the app'));
        $client->flush();
        self::assertSame(2, $transport->sends);
    }

    public function test_a_capture_in_before_send_does_not_recurse_through_fibers(): void
    {
        $calls = 0;
        $client = null;
        $client = $this->client(['before_send' => static function (array $event) use (&$client, &$calls): array {
            $calls++;
            (new \Fiber(static fn() => $client?->captureMessage('inside')))->start();

            return $event;
        }]);
        $client->captureMessage('x');

        self::assertSame(1, $calls);
        self::assertSame(1, $client->pending());
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function test_after_a_fork_only_the_parent_sends_its_events(): void
    {
        $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/Fixtures/fork.php'));

        self::assertSame("child: child event\nparent: parent event\n", $output);
    }

    public function test_the_breadcrumbs_have_a_limit_in_bytes(): void
    {
        $client = $this->client();
        for ($i = 0; $i < 50; $i++) {
            $client->addBreadcrumb('crumb ' . $i, data: array_fill(0, 12, str_repeat('ab ', 340)));
        }
        $crumbs = $client->getScope()->getBreadcrumbs();

        self::assertLessThan(50, count($crumbs));
        self::assertSame('crumb 49', $crumbs[array_key_last($crumbs)]['message']);
        self::assertLessThanOrEqual(Scope::MAX_BREADCRUMB_BYTES + 100, strlen((string) json_encode($crumbs)));

        // The count of the bytes also goes down.
        $client->getScope()->clearBreadcrumbs();
        $client->addBreadcrumb('after');
        self::assertCount(1, $client->getScope()->getBreadcrumbs());
    }

    public function test_a_breadcrumb_is_scrubbed_one_time_for_many_events_and_scopes(): void
    {
        $client = $this->client();
        $calls = 0;
        $client->getScope()->addBreadcrumb(['message' => 'a']);
        $scrub = static function (array $crumb) use (&$calls): array {
            $calls++;

            return $crumb;
        };
        $client->getScope()->scrubBreadcrumbs($scrub);
        $client->pushScope()->addBreadcrumb(['message' => 'b']);
        $client->getScope()->scrubBreadcrumbs($scrub);
        $client->getScope()->scrubBreadcrumbs($scrub);

        self::assertSame(2, $calls);
    }

    public function test_the_breadcrumbs_of_each_source_are_scrubbed(): void
    {
        $client = $this->client();
        $client->getScope()->addBreadcrumb(['timestamp' => '2026-12-23T10:00:00.000Z', 'message' => 'password=hunter2a']);
        $client->addBreadcrumb('', data: ['note' => 'password=hunter2b']);
        $client->addEventProcessor(static function (array $event): array {
            $event['breadcrumbs'][0]['message'] = 'password=hunter2c';

            return $event;
        });
        $client->captureMessage('x', fields: ['breadcrumbs' => [['timestamp' => '2026-12-23T10:00:00.000Z', 'message' => 'password=hunter2d']]]);
        $client->captureMessage('x', fields: ['breadcrumbs' => [['timestamp' => '2026-12-23T10:00:00.000Z', 'message' => 'password=hunter2d']]]);
        $client->flush();
        $wire = (string) json_encode($this->transport->batches);

        self::assertStringNotContainsString('hunter2', $wire);
        self::assertSame(3, count($this->transport->events()[0]['breadcrumbs']));
    }

    public function test_the_setup_problem_is_in_the_log_one_time_for_all_the_requests(): void
    {
        $clock = TestClock::start();
        $shared = new MemoryStateStore();
        $writer = function (string $message): void {
            $this->logged[] = $message;
        };
        for ($request = 0; $request < 10; $request++) {
            (new SdkLogger($writer, new SendState($shared)))->setup('The SDK has no URL.');
        }
        self::assertCount(1, $this->logged);

        $clock->forward(SdkLogger::SETUP_SECONDS + 1);
        (new SdkLogger($writer, new SendState($shared)))->setup('The SDK has no URL.');
        self::assertCount(2, $this->logged);
    }

    public function test_a_log_line_stays_on_one_line_and_has_a_limit(): void
    {
        $logger = new SdkLogger(function (string $message): void {
            $this->logged[] = $message;
        });
        $logger->error("first\r\nsecond\e[31m" . str_repeat('x', 10_000));

        self::assertStringNotContainsString("\n", $this->logged[0]);
        self::assertStringNotContainsString("\e", $this->logged[0]);
        self::assertLessThan(2_100, strlen($this->logged[0]));
    }

    public function test_a_buffer_with_no_space_builds_no_more_events(): void
    {
        $built = 0;
        $client = $this->client([
            'max_buffer_bytes' => 100_000,
            'before_send' => static function (array $event) use (&$built): array {
                $built++;

                return $event;
            },
        ]);
        $client->holdAutoFlush();
        $capture = static fn(): ?string => $client->captureMessage('x', fields: ['extra' => array_fill(0, 10, str_repeat('a b ', 250))]);
        for ($i = 0; $i < 1000; $i++) {
            $capture();
        }
        self::assertSame($client->pending() + 1, $built);
        self::assertSame(['event' => 1000 - $client->pending()], $client->state()->dropped());

        $client->flush();
        self::assertNotNull($capture());
    }

    public function test_one_large_event_does_not_close_the_buffer(): void
    {
        $client = $this->client(['max_buffer_bytes' => 100_000]);
        $client->holdAutoFlush();
        self::assertNotNull($client->captureMessage('small'));
        self::assertNull($client->captureMessage('large', fields: ['extra' => array_fill(0, 100, str_repeat('a b ', 250))]));
        self::assertNotNull($client->captureMessage('small'));
    }
}
