<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Exception;
use LogicException;
use Mothtrap\Client;
use Mothtrap\Event\EventFactory;
use Mothtrap\Options;
use Mothtrap\Tests\Support\Schema;
use Mothtrap\Transport\MemoryTransport;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * The exception list of protocol 1.3 (PROTOCOL.md, section 10, "Linked
 * exceptions and exception groups").
 */
final class ExceptionChainTest extends TestCase
{
    private MemoryTransport $transport;

    /**
     * @param  array<string, mixed>  $options
     */
    private function client(array $options = []): Client
    {
        $this->transport = new MemoryTransport();

        return new Client(new Options([
            'transport' => $this->transport,
            'project_root' => dirname(__DIR__, 2),
        ] + $options));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function exceptionsOf(Client $client): array
    {
        $client->flush();
        $events = $this->transport->events();
        self::assertCount(1, $events);
        Schema::assertValidEvent($events[0]);
        self::assertIsArray($events[0]['exceptions']);

        /** @var list<array<string, mixed>> */
        return $events[0]['exceptions'];
    }

    public function test_a_chain_has_the_source_and_the_ids_of_each_link(): void
    {
        $client = $this->client();
        $client->captureException(new LogicException('outer', 0, new RuntimeException('middle', 0, new Exception('inner'))));
        $exceptions = $this->exceptionsOf($client);

        self::assertSame(['outer', 'middle', 'inner'], array_column($exceptions, 'message'));
        self::assertSame(['type' => 'generic', 'handled' => true, 'exception_id' => 0], $exceptions[0]['mechanism']);
        self::assertSame(['type' => 'chained', 'handled' => true, 'source' => 'previous', 'exception_id' => 1, 'parent_id' => 0], $exceptions[1]['mechanism']);
        self::assertSame(['type' => 'chained', 'handled' => true, 'source' => 'previous', 'exception_id' => 2, 'parent_id' => 1], $exceptions[2]['mechanism']);
    }

    public function test_the_first_exception_keeps_its_mechanism(): void
    {
        $client = $this->client();
        $client->captureException(new LogicException('outer', 0, new RuntimeException('inner')), ['type' => 'php.exception_handler', 'handled' => false]);
        $exceptions = $this->exceptionsOf($client);

        self::assertSame(['type' => 'php.exception_handler', 'handled' => false, 'exception_id' => 0], $exceptions[0]['mechanism']);
        self::assertSame(['type' => 'chained', 'handled' => false, 'source' => 'previous', 'exception_id' => 1, 'parent_id' => 0], $exceptions[1]['mechanism']);
    }

    public function test_one_exception_has_no_source_and_no_ids(): void
    {
        $client = $this->client();
        $client->captureException(new RuntimeException('alone'));
        $exceptions = $this->exceptionsOf($client);

        self::assertCount(1, $exceptions);
        self::assertSame(['type' => 'generic', 'handled' => true], $exceptions[0]['mechanism']);
    }

    public function test_the_list_keeps_the_first_ten_exceptions(): void
    {
        $error = new RuntimeException('exception 14');
        for ($i = 13; $i >= 0; $i--) {
            $error = new RuntimeException('exception ' . $i, 0, $error);
        }
        $client = $this->client();
        $client->captureException($error);
        $exceptions = $this->exceptionsOf($client);

        self::assertCount(EventFactory::MAX_EXCEPTIONS, $exceptions);
        self::assertSame('exception 0', $exceptions[0]['message']);
        self::assertSame('exception 9', $exceptions[9]['message']);
        foreach ($exceptions as $position => $exception) {
            self::assertIsArray($exception['mechanism']);
            self::assertSame($position, $exception['mechanism']['exception_id']);
            if ($position > 0) {
                self::assertSame($position - 1, $exception['mechanism']['parent_id']);
            }
        }
    }

    public function test_a_loop_of_previous_exceptions_ends(): void
    {
        $first = new RuntimeException('first');
        $second = new LogicException('second', 0, $first);
        // The constructor cannot make a loop, so the test makes one with
        // reflection.
        (new ReflectionProperty(Exception::class, 'previous'))->setValue($first, $second);
        $client = $this->client();
        $client->captureException($second);
        $exceptions = $this->exceptionsOf($client);

        self::assertSame(['second', 'first'], array_column($exceptions, 'message'));
        self::assertIsArray($exceptions[1]['mechanism']);
        self::assertSame(1, $exceptions[1]['mechanism']['exception_id']);
        self::assertSame(0, $exceptions[1]['mechanism']['parent_id']);
    }

    public function test_an_anonymous_class_gives_a_name_with_no_path(): void
    {
        $client = $this->client();
        $client->captureException(new class ('x') extends RuntimeException {});

        self::assertSame('RuntimeException@anonymous', $this->exceptionsOf($client)[0]['type']);
    }

    public function test_the_public_values_of_an_exception_need_an_option(): void
    {
        $client = $this->client();
        $client->captureException(new class ('x') extends RuntimeException {
            public string $name = 'Ana Lopez';
        });
        $client->flush();

        self::assertArrayNotHasKey('exception', $this->transport->events()[0]['contexts']);
        self::assertStringNotContainsString('Ana Lopez', (string) json_encode($this->transport->events()[0]['contexts']));
    }

    public function test_the_public_values_of_an_exception_are_in_a_context(): void
    {
        $client = $this->client(['send_exception_properties' => true]);
        $client->captureException(new class ('x') extends RuntimeException {
            public int $orderId = 42;

            public ?string $gateway = 'mail ana@example.com';

            public string $apiToken = 'hunter2';

            public bool $retry = false;

            public ?string $nothing = null;

            /** @var list<int> */
            public array $list = [1];

            protected string $hidden = 'protected';

            public function __get(string $name): never
            {
                throw new RuntimeException('The SDK must not call this method.');
            }
        });
        $client->flush();

        self::assertSame(
            ['orderId' => 42, 'gateway' => 'mail ana@example.com', 'apiToken' => '[Filtered]', 'retry' => false],
            (array) $this->transport->events()[0]['contexts']['exception'],
        );
    }

    #[RequiresPhp('>= 8.4.0')]
    public function test_a_property_hook_of_an_exception_does_not_run(): void
    {
        $class = eval('return new class ("x") extends RuntimeException {
            public int $calls = 0;
            public string $plan { get { $this->calls++; return "gold"; } }
            public string $name = "Ana" { get { $this->calls++; return $this->name; } }
        };');
        $client = $this->client(['send_exception_properties' => true]);
        $client->captureException($class);
        $client->flush();

        self::assertSame(['calls' => 0], (array) $this->transport->events()[0]['contexts']['exception']);
    }
}
