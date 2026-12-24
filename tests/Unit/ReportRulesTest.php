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
use Mothtrap\Transport\MemoryStateStore;
use Mothtrap\Transport\MemoryTransport;
use PHPUnit\Framework\Attributes\DataProvider;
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
        yield 'enabled' => [['enabled' => false], $message, 'enabled'];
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
        self::assertStringContainsString('outage pause', $causes()[3]);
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
