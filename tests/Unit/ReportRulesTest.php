<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use ArrayObject;
use Closure;
use LogicException;
use Mothtrap\Client;
use Mothtrap\Http\HttpResponse;
use Mothtrap\Level;
use Mothtrap\Options;
use Mothtrap\Scope;
use Mothtrap\Tests\Support\FakeHttpClient;
use Mothtrap\Tests\Support\TestClock;
use Mothtrap\Time;
use Mothtrap\Transport\MemoryStateStore;
use Mothtrap\Transport\MemoryTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The options that decide what the app reports: ignore_messages,
 * ignore_transactions, ignore_loggers, min_level and debug.
 */
final class ReportRulesTest extends TestCase
{
    private MemoryTransport $transport;

    /** @var list<string> */
    private array $logged = [];

    protected function tearDown(): void
    {
        Time::useClock(null);
        putenv('MOTHTRAP_ENABLED');
        putenv('MOTHTRAP_DEBUG');
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function client(array $options = []): Client
    {
        $this->transport = new MemoryTransport();
        $this->logged = [];

        return new Client(new Options($options + [
            'transport' => $this->transport,
            'release' => null,
            'mode' => 'request',
            'logger' => function (string $line): void {
                $this->logged[] = $line;
            },
        ]));
    }

    /**
     * @return iterable<string, array{mixed, string, bool}>
     */
    public static function messages(): iterable
    {
        yield 'a part of the text' => [['gone away'], 'MySQL server has gone away', true];
        yield 'upper case counts' => [['Gone Away'], 'MySQL server has gone away', false];
        yield 'an expression' => [['/^mysql .* away$/i'], 'MySQL server has gone away', true];
        yield 'an expression that does not match' => [['/^server/'], 'MySQL server has gone away', false];
        yield 'one text and no list' => ['gone, away', 'gone, away', true];
        yield 'the sign * is only a sign' => [['a*c'], 'abc', false];
        yield 'a path is a text' => [['/var/www/app/cache'], 'cannot write /var/www/app/cache/x', true];
        yield 'the modifier n of PHP 8.2' => [['/^(gone)/n'], 'gone away', true];
        yield 'the second pattern' => [['x1', 'gone'], 'gone', true];
    }

    #[DataProvider('messages')]
    public function test_ignore_messages(mixed $patterns, string $message, bool $ignored): void
    {
        $client = $this->client(['ignore_messages' => $patterns]);

        self::assertSame($ignored, $client->captureException(new RuntimeException($message)) === null);
        self::assertSame($ignored, $client->captureMessage($message) === null);
        self::assertSame($ignored, $client->captureEvent(['message' => ['formatted' => $message]]) === null);
        self::assertSame($ignored, $client->captureEvent(['exceptions' => [['type' => 'E', 'message' => $message]]]) === null);
        self::assertSame([], $this->logged);
    }

    public function test_ignore_messages_reads_the_template_of_an_event(): void
    {
        $client = $this->client(['ignore_messages' => ['{id}']]);

        self::assertNull($client->captureMessage('Order {id} failed', 'error', ['id' => 7]));
        self::assertNull($client->captureEvent(['message' => ['template' => 'Order {id} failed', 'formatted' => 'Order 7 failed']]));
        self::assertNotNull($client->captureEvent(['message' => ['formatted' => 'Order 7 failed']]));
    }

    public function test_ignore_messages_reads_the_template_and_the_text_with_the_values(): void
    {
        $client = $this->client(['ignore_messages' => ['Order {id}', 'of Ana']]);

        self::assertNull($client->captureMessage('Order {id} failed', 'error', ['id' => 7]));
        self::assertNull($client->captureMessage('The cart of {name} is empty', 'error', ['name' => 'Ana']));
        self::assertNotNull($client->captureMessage('The cart of {name} is empty', 'error', ['name' => 'Bob']));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function names(): iterable
    {
        yield 'equal' => ['GET /up', 'GET /up', true];
        yield 'only a part' => ['GET /up', 'GET /upload', false];
        yield 'a wildcard at the end' => ['GET /health*', 'GET /health/db', true];
        yield 'a wildcard at the start' => ['*/up', 'POST /up', true];
        yield 'a wildcard in the middle' => ['GET /*/up', 'GET /a/b/up', true];
        yield 'the parts do not share letters' => ['ab*ba', 'aba', false];
        yield 'two wildcards' => ['*Jobs*Sync*', 'App\Jobs\SyncOrders', true];
        yield 'the other signs are only signs' => ['GET /o/{id?}', 'GET /o/{id?}', true];
        yield 'an expression' => ['/^(GET|HEAD) \/up$/', 'HEAD /up', true];
    }

    #[DataProvider('names')]
    public function test_ignore_transactions_and_ignore_loggers(string $pattern, string $name, bool $ignored): void
    {
        $client = $this->client(['ignore_transactions' => [$pattern]]);
        $client->getScope()->setTransaction($name);
        self::assertSame($ignored, $client->captureException(new RuntimeException('x')) === null);
        self::assertSame($ignored, $client->captureMessage('x') === null);
        self::assertSame($ignored, $client->captureEvent(['message' => ['formatted' => 'x']]) === null);

        $client = $this->client(['ignore_loggers' => [$pattern]]);
        self::assertSame($ignored, $client->captureException(new RuntimeException('x'), fields: ['logger' => $name]) === null);
        self::assertSame($ignored, $client->captureMessage('x', fields: ['logger' => $name]) === null);
        self::assertNotNull($client->captureMessage('no logger'));
    }

    public function test_the_transaction_of_the_event_wins_over_the_scope(): void
    {
        $client = $this->client(['ignore_transactions' => ['GET /up']]);
        $client->getScope()->setTransaction('GET /up');

        self::assertNotNull($client->captureMessage('x', fields: ['transaction' => 'GET /orders']));
        self::assertNull($client->captureMessage('x'));
        $client->getScope()->setTransaction('GET /orders');
        self::assertNull($client->captureMessage('x', fields: ['transaction' => 'GET /up']));
    }

    public function test_the_transaction_of_an_integration_and_of_a_processor_counts(): void
    {
        $client = $this->client(['ignore_transactions' => ['livewire counter', 'late']]);
        $client->resolveTransactionUsing(static fn(?string $current): ?string => $current === 'POST /update' ? 'livewire counter' : $current);
        $client->getScope()->setTransaction('POST /update');
        self::assertNull($client->captureMessage('x'));

        $client->getScope()->setTransaction('GET /');
        self::assertNotNull($client->captureMessage('x'));
        $client->addEventProcessor(static fn(array $event): array => ['transaction' => 'late'] + $event);
        self::assertNull($client->captureMessage('x'));
    }

    public function test_an_integration_that_throws_loses_no_event(): void
    {
        $client = $this->client(['ignore_transactions' => ['x']]);
        $client->resolveTransactionUsing(static fn(): string => throw new LogicException('broken'));

        self::assertNotNull($client->captureMessage('hello'));
    }

    public function test_ignore_exceptions_applies_to_the_hint_of_an_event(): void
    {
        $client = $this->client(['ignore_exceptions' => [RuntimeException::class]]);

        self::assertNull($client->captureEvent(['message' => ['formatted' => 'x']], new RuntimeException('x')));
        self::assertNotNull($client->captureEvent(['message' => ['formatted' => 'x']], new LogicException('x')));
    }

    public function test_min_level(): void
    {
        $client = $this->client(['min_level' => 'error']);

        self::assertNull($client->captureMessage('x', 'warning'));
        self::assertNull($client->captureMessage('x', Level::Info));
        self::assertNull($client->captureException(new RuntimeException('x'), level: Level::Warning));
        self::assertNull($client->captureEvent(['level' => 'info', 'message' => ['formatted' => 'x']]));
        self::assertNotNull($client->captureMessage('x', 'error'));
        self::assertNotNull($client->captureException(new RuntimeException('x')));
        self::assertNotNull($client->captureEvent(['message' => ['formatted' => 'no level means error']]));
        // The level of the scope is the level of the event.
        $client->withScope(static function (Scope $scope) use ($client): void {
            $scope->setLevel(Level::Debug);
            self::assertNull($client->captureMessage('x', 'error'));
        });
    }

    public function test_no_option_changes_nothing(): void
    {
        $client = $this->client();

        self::assertNotNull($client->captureMessage('x', 'debug'));
        self::assertNotNull($client->captureException(new RuntimeException('')));
        self::assertSame([], $this->logged);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function badValues(): iterable
    {
        yield 'an expression that PHP cannot read' => ['ignore_messages', ['/(/', 'gone']];
        yield 'a modifier of another language' => ['ignore_messages', ['/x/g', 'gone']];
        yield 'a modifier in upper case' => ['ignore_messages', ['/^timeout/I', 'gone']];
        yield 'an empty text' => ['ignore_messages', ['', 'gone']];
        yield 'a space' => ['ignore_messages', ['  ', 'gone']];
        yield 'an object' => ['ignore_messages', [new ArrayObject(), 'gone']];
        yield 'null' => ['ignore_messages', [null, 'gone']];
        yield 'no list' => ['ignore_messages', new ArrayObject(['x'])];
        yield 'transactions' => ['ignore_transactions', ['/[/']];
        yield 'loggers' => ['ignore_loggers', [['x']]];
        yield 'an unknown level' => ['min_level', 'loud'];
        yield 'a level that is no text' => ['min_level', ['error']];
        yield 'a tag that is no text' => ['tags', ['region' => ['mx']]];
        yield 'a tag with a long name' => ['tags', [str_repeat('x', 65) => 'mx']];
        yield 'tags that are no list' => ['tags', 'region=mx'];
    }

    #[DataProvider('badValues')]
    public function test_a_bad_value_gives_one_log_line_and_loses_no_event(string $option, mixed $value): void
    {
        // The error handler of the app must not see the warning of PCRE.
        set_error_handler(static fn(int $type, string $message): bool => throw new LogicException($message));
        try {
            $client = $this->client([$option => $value, 'mode' => 'request']);
            $client->getScope()->setTransaction('GET /');
            self::assertNotNull($client->captureMessage('hello', 'debug', fields: ['logger' => 'app']));
            self::assertNotNull($client->captureException(new RuntimeException('hello')));
            self::assertSame(is_array($value) && in_array('gone', $value, true), $client->captureMessage('gone') === null);
        } finally {
            restore_error_handler();
        }

        self::assertCount(1, $this->logged);
        self::assertStringContainsString($option, $this->logged[0]);
    }

    public function test_an_expression_that_needs_too_much_time_loses_no_event(): void
    {
        $client = $this->client(['ignore_messages' => ['/^(a+)+$/']]);
        $started = hrtime(true);

        self::assertNotNull($client->captureMessage(str_repeat('a', 5000) . 'b'));
        self::assertLessThan(1.0, (hrtime(true) - $started) / 1e9);
    }

    public function test_a_very_long_message_costs_little(): void
    {
        $client = $this->client(['ignore_messages' => ['/x+y/', 'needle'], 'ignore_transactions' => ['*a*b*c*']]);
        $client->getScope()->setTransaction(str_repeat('ab', 100_000));
        $started = hrtime(true);

        self::assertNotNull($client->captureMessage(str_repeat('x', 10_000_000)));
        self::assertLessThan(1.0, (hrtime(true) - $started) / 1e9);
    }

    public function test_an_ignored_event_is_not_built(): void
    {
        $client = $this->client(['ignore_messages' => ['noise'], 'sample_rate' => 0]);
        $client->addEventProcessor(static fn(): never => self::fail('The SDK built the event.'));
        $started = hrtime(true);
        for ($i = 0; $i < 100_000; $i++) {
            $client->captureMessage('noise');
        }

        self::assertLessThan(3.0, (hrtime(true) - $started) / 1e9);
        self::assertSame(0, $client->pending());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, Closure(Client): mixed, string}>
     */
    public static function causes(): iterable
    {
        $message = static fn(Client $client): ?string => $client->captureMessage('secret text', 'info', fields: ['logger' => 'app', 'transaction' => 'GET /']);
        yield 'enabled' => [['enabled' => false], $message, 'the option enabled is false'];
        yield 'enabled, for an exception' => [['enabled' => false], static function (Client $client): void {
            $error = new RuntimeException('secret text');
            $client->captureException($error);
            $client->captureException($error);
        }, 'the option enabled is false'];
        yield 'no url' => [['transport' => null, 'url' => null, 'key' => 'mts_0123456789abcdef0123456789abcdef'], $message, 'the option url or the option key is empty'];
        yield 'a bad url' => [['transport' => null, 'url' => 'http://errors.example.com', 'key' => 'mts_0123456789abcdef0123456789abcdef'], $message, 'the option url is not valid'];
        yield 'a bad key' => [['transport' => null, 'url' => 'https://errors.example.com', 'key' => "mts_ab cd"], $message, 'the option key is not valid'];
        yield 'before_send that throws' => [['before_send' => static fn(): never => throw new LogicException('x')], $message, 'before_send threw an exception'];
        yield 'the size' => [['scrub' => false], static fn(Client $client): ?string => $client->captureEvent(['message' => ['formatted' => 'x'], 'modules' => array_fill_keys(range(1, 2000), str_repeat('secret ', 150))]), 'larger than 1 MiB'];
        yield 'a processor that changes the transaction' => [['ignore_transactions' => ['late']], static function (Client $client) use ($message): void {
            $client->addEventProcessor(static fn(array $event): array => ['transaction' => 'late'] + $event);
            $message($client);
        }, 'ignore_transactions'];
        yield 'a capture inside a processor' => [[], static function (Client $client) use ($message): void {
            $client->addEventProcessor(static function (array $event) use ($client, $message): array {
                $message($client);

                return $event;
            });
            $message($client);
        }, 'a capture inside before_send'];
        yield 'an error in the SDK' => [[], static function (Client $client) use ($message): void {
            $client->addEventProcessor(static fn(): string => 'no array');
            $message($client);
        }, 'an error in the SDK'];
        yield 'an integration' => [['ignore_loggers' => ['stack']], static fn(Client $client): bool => $client->ignoresLogger('stack'), 'ignore_loggers'];
        yield 'min_level' => [['min_level' => 'error', 'ignore_messages' => ['secret']], $message, 'min_level'];
        yield 'ignore_messages' => [['ignore_messages' => ['secret'], 'sample_rate' => 0], $message, 'ignore_messages'];
        yield 'ignore_transactions' => [['ignore_transactions' => ['*']], $message, 'ignore_transactions'];
        yield 'ignore_loggers' => [['ignore_loggers' => ['app']], $message, 'ignore_loggers'];
        yield 'ignore_exceptions' => [['ignore_exceptions' => [RuntimeException::class]], static fn(Client $client): ?string => $client->captureException(new RuntimeException('secret text')), 'ignore_exceptions'];
        yield 'sample_rate' => [['sample_rate' => 0], $message, 'sample_rate'];
        yield 'before_send' => [['before_send' => static fn(): ?array => null], $message, 'before_send'];
        yield 'the buffer' => [['max_buffer_items' => 1], static fn(Client $client): array => [$client->captureMessage('a'), $client->captureMessage('b')], 'max_buffer_items'];
        yield 'a processor' => [[], static function (Client $client) use ($message): void {
            $client->addEventProcessor(static fn(): ?array => null);
            $message($client);
        }, 'event processor'];
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  Closure(Client): mixed  $capture
     */
    #[DataProvider('causes')]
    public function test_debug_tells_the_cause(array $options, Closure $capture, string $cause): void
    {
        $capture($this->client($options));
        self::assertSame([], preg_grep('/did not go out/', $this->logged));

        $capture($this->client($options + ['debug' => true]));
        $lines = array_values((array) preg_grep('/did not go out/', $this->logged));
        self::assertCount(1, $lines);
        self::assertStringContainsString($cause, $lines[0]);
        self::assertStringNotContainsString('secret', implode("\n", $this->logged));
    }

    public function test_debug_tells_why_a_send_lost_an_event(): void
    {
        $http = new FakeHttpClient();
        $client = $this->client([
            'debug' => true, 'transport' => null, 'http_client' => $http, 'state_store' => new MemoryStateStore(),
            'url' => 'https://errors.example.com', 'key' => 'mts_0123456789abcdef0123456789abcdef',
        ]);
        $causes = fn(): array => array_values((array) preg_grep('/did not go out/', $this->logged));

        $client->captureMessage('accepted');
        $client->flush();
        self::assertSame([], $causes());

        $id = $client->captureMessage('rejected');
        $http->queue(new HttpResponse(202, [], (string) json_encode([
            'protocol' => '1.3', 'project_id' => 7, 'accepted' => 0, 'rejected' => 1,
            'items' => [['id' => $id, 'status' => 'rejected', 'error' => ['code' => 'invalid_item', 'message' => 'x']]],
        ])));
        $client->flush();
        self::assertCount(1, $causes());
        self::assertStringContainsString('invalid_item', $causes()[0]);

        $http->queue(FakeHttpClient::error(503, 'cannot_store'));
        $client->captureMessage('a');
        $client->captureMessage('b');
        $client->flush();
        self::assertNull($client->captureMessage('in the pause'));
        self::assertCount(4, $causes());
        self::assertStringContainsString('cannot_store', $causes()[1]);
        self::assertMatchesRegularExpression('/Cause: an outage pause, .*cannot_store.*, until \d{4}-\d\d-\d\d \d\d:\d\d:\d\d UTC\.$/', $causes()[3]);
    }

    /**
     * @return iterable<string, array{HttpResponse, string}>
     */
    public static function refusals(): iterable
    {
        yield 'the key is off' => [FakeHttpClient::error(403, 'key_disabled'), 'the server refused the key, the server answered key_disabled'];
        yield 'a limit' => [new HttpResponse(429, ['retry-after' => '60'], '{"error":{"code":"rate_limited","message":"x"}}'), 'a rate limit, the server set it for this key'];
    }

    #[DataProvider('refusals')]
    public function test_debug_tells_the_cause_and_the_end_of_a_refusal(HttpResponse $answer, string $cause): void
    {
        $http = new FakeHttpClient();
        $client = $this->client([
            'debug' => true, 'transport' => null, 'http_client' => $http, 'state_store' => new MemoryStateStore(),
            'url' => 'https://errors.example.com', 'key' => 'mts_0123456789abcdef0123456789abcdef',
        ]);
        $http->queue($answer);
        $client->captureMessage('a');
        $client->flush();
        $this->logged = [];

        self::assertNull($client->captureMessage('b'));
        $lines = array_values((array) preg_grep('/did not go out/', $this->logged));
        self::assertCount(1, $lines);
        self::assertStringContainsString($cause, $lines[0]);
        self::assertMatchesRegularExpression('/, until \d{4}-\d\d-\d\d \d\d:\d\d:\d\d UTC\.$/', $lines[0]);
    }

    #[TestWith([30.0, '/an outage pause, .*cannot_store, until .* UTC\.$/'])]
    #[TestWith([90.0, '/an outage pause started after its capture\.$/'])]
    public function test_debug_tells_why_an_event_from_before_a_pause_does_not_go_out(float $seconds, string $cause): void
    {
        $clock = TestClock::start();
        $http = new FakeHttpClient();
        $options = [
            'debug' => true, 'transport' => null, 'http_client' => $http, 'state_store' => new MemoryStateStore(),
            'url' => 'https://errors.example.com', 'key' => 'mts_0123456789abcdef0123456789abcdef',
        ];
        $waiting = $this->client($options);
        $waiting->captureMessage('a');
        $clock->forward(1);
        $other = $this->client($options);
        $other->captureMessage('b');
        $http->queue(FakeHttpClient::error(503, 'cannot_store'));
        $other->flush();
        $this->logged = [];
        $clock->forward($seconds);
        $waiting->flush();

        $lines = array_values((array) preg_grep('/did not go out/', $this->logged));
        self::assertCount(1, $lines);
        self::assertMatchesRegularExpression($cause, $lines[0]);
    }

    #[DataProvider('refusals')]
    public function test_debug_tells_why_the_second_request_of_a_send_did_not_start(HttpResponse $answer, string $cause): void
    {
        $http = new FakeHttpClient();
        $client = $this->client([
            'debug' => true, 'transport' => null, 'http_client' => $http, 'state_store' => new MemoryStateStore(),
            'url' => 'https://errors.example.com', 'key' => 'mts_0123456789abcdef0123456789abcdef',
        ]);
        for ($i = 0; $i < 120; $i++) {
            $client->captureMessage('a');
        }
        $http->queue($answer);
        $client->flush();

        $lines = (array) preg_grep('/did not go out/', $this->logged);
        self::assertCount(1, $http->requests);
        self::assertCount(120, $lines);
        self::assertNotEmpty(preg_grep('/' . preg_quote($cause, '/') . ', until .* UTC\.$/', $lines));
    }

    public function test_an_integration_gives_the_real_cause_of_a_client_that_is_off(): void
    {
        $client = $this->client(['enabled' => false, 'debug' => true])->setOffCause('the config is not valid');
        $client->captureMessage('x');
        $client->explainOff();

        self::assertSame(array_fill(0, 2, '[mothtrap] An event did not go out. Cause: the config is not valid.'), $this->logged);
    }

    public function test_a_second_capture_of_an_exception_is_no_lost_event(): void
    {
        $client = $this->client(['debug' => true]);
        $error = new RuntimeException('x');

        self::assertNotNull($client->captureException($error));
        self::assertNull($client->captureException($error));
        self::assertSame([], $this->logged);
    }

    public function test_debug_writes_one_line_for_each_event(): void
    {
        $client = $this->client(['debug' => true, 'sample_rate' => 0]);
        $client->captureMessage('a');
        $client->captureMessage('a');

        self::assertCount(2, $this->logged);
    }

    public function test_a_logger_that_captures_does_not_make_a_loop(): void
    {
        $client = null;
        $client = new Client(new Options(['release' => null, 'transport' => new MemoryTransport(), 'debug' => true, 'sample_rate' => 0, 'logger' => static function (string $line) use (&$client): void {
            $client?->captureMessage($line);
        }]));

        self::assertNull($client->captureMessage('x'));
    }

    public function test_the_environment_turns_the_sdk_off_and_debug_on(): void
    {
        putenv('MOTHTRAP_ENABLED=false');
        putenv('MOTHTRAP_DEBUG=true');
        self::assertFalse((new Options(['release' => null]))->enabled);
        self::assertTrue((new Options(['release' => null]))->debug);
        self::assertTrue((new Options(['release' => null, 'enabled' => true]))->enabled);
        putenv('MOTHTRAP_ENABLED');
        putenv('MOTHTRAP_DEBUG');
        self::assertTrue((new Options(['release' => null]))->enabled);
        self::assertFalse((new Options(['release' => null]))->debug);
    }
}
