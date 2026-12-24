<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use ArrayObject;
use Exception;
use LogicException;
use Mothtrap\Client;
use Mothtrap\Options;
use Mothtrap\Scope;
use Mothtrap\Tests\Support\Schema;
use Mothtrap\Transport\MemoryTransport;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * The data that the app gives must be in the event: the code of an exception,
 * the fields of a user and the tags for all events.
 */
final class AppDataTest extends TestCase
{
    private MemoryTransport $transport;

    /** @var list<string> */
    private array $logged = [];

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
     * @return array<mixed>
     */
    private function lastEvent(Client $client): array
    {
        $client->flush();
        $events = $this->transport->events();
        self::assertNotSame([], $events);
        $event = json_decode((string) json_encode($events[count($events) - 1]), true);
        Schema::assertValidEvent($events[count($events) - 1]);

        return $event;
    }

    public function test_the_code_of_an_exception_is_in_the_event(): void
    {
        $client = $this->client();
        $client->captureException(new RuntimeException('x', 1042));
        self::assertSame(['code' => 1042], $this->lastEvent($client)['contexts']['exception']);

        $client->captureException(new RuntimeException('x'));
        self::assertArrayNotHasKey('exception', $this->lastEvent($client)['contexts']);
    }

    public function test_the_sqlstate_of_a_database_error_is_in_the_event(): void
    {
        $client = $this->client();
        try {
            (new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]))->exec('select * from missing');
            self::fail('The query must fail.');
        } catch (PDOException $error) {
            $client->captureException($error);
        }

        self::assertSame(['code' => 'HY000', 'sqlstate' => 'HY000'], $this->lastEvent($client)['contexts']['exception']);
    }

    public function test_a_strange_code_does_not_go_out(): void
    {
        $client = $this->client();
        foreach ([str_repeat('x', 65), ['a'], new ArrayObject(), '', '0'] as $code) {
            $client->captureException(new class ($code) extends Exception {
                public function __construct(mixed $code)
                {
                    parent::__construct('x');
                    $this->code = $code;
                }
            });
            self::assertArrayNotHasKey('exception', $this->lastEvent($client)['contexts']);
        }
    }

    public function test_the_exception_context_of_the_app_stays(): void
    {
        $client = $this->client();
        $client->getScope()->setContext('exception', ['code' => 'PAY-7', 'step' => 'charge']);
        $client->captureException(new RuntimeException('x', 5));

        self::assertEquals(['code' => 'PAY-7', 'step' => 'charge'], $this->lastEvent($client)['contexts']['exception']);
    }

    public function test_the_properties_of_an_http_client_never_go_out(): void
    {
        $client = $this->client(['send_exception_properties' => true]);
        $client->captureException(new class ('x', 7) extends Exception {
            public string $orderId = 'A-1';

            public string $config = 'c1';

            public string $request = 'r1';

            public string $response = 'r2';

            public string $Headers = 'h1';
        });

        self::assertEquals(['orderId' => 'A-1', 'code' => 7], $this->lastEvent($client)['contexts']['exception']);
    }

    public function test_an_unknown_user_field_goes_to_user_data(): void
    {
        $client = $this->client();
        $client->getScope()->setUser(['id' => 7, 'plan' => 'pro', 'team_id' => 3, 'api_token' => 'abc', 'data' => ['plan' => 'gold', 'age' => 5]]);
        $client->captureMessage('x');

        self::assertEquals(['id' => 7, 'data' => ['plan' => 'gold', 'age' => 5, 'team_id' => 3, 'api_token' => '[Filtered]']], $this->lastEvent($client)['user']);
        self::assertSame([], $this->logged);
    }

    public function test_the_personal_fields_obey_their_options_also_in_user_data(): void
    {
        $user = ['id' => 7, 'email' => 'ana@example.com', 'name' => 'Ana', 'ip' => '203.0.113.9', 'data' => ['userName' => 'ana1', 'ip_address' => '203.0.113.9', 'plan' => 'pro']];
        $client = $this->client(['debug' => true]);
        $client->getScope()->setUser($user);
        $client->captureMessage('x');
        $client->captureMessage('x');

        self::assertSame(['id' => 7, 'data' => ['plan' => 'pro']], $this->lastEvent($client)['user']);
        // One line for each option, one time for each process.
        self::assertCount(3, $this->logged);
        foreach (['send_user_email', 'send_user_name', 'send_user_ip'] as $option) {
            self::assertStringContainsString($option, implode("\n", $this->logged));
        }
        self::assertStringNotContainsString('ana', strtolower(implode("\n", $this->logged)));

        $client = $this->client(['send_user_name' => true, 'send_user_ip' => true]);
        $client->getScope()->setUser($user);
        $client->captureMessage('x');
        self::assertEquals(['id' => 7, 'name' => 'Ana', 'data' => ['ip' => '203.0.113.9', 'userName' => 'ana1', 'ip_address' => '203.0.113.9', 'plan' => 'pro']], $this->lastEvent($client)['user']);
        self::assertSame([], $this->logged);
    }

    public function test_an_id_object_and_many_fields_have_the_limits_of_the_sdk(): void
    {
        $client = $this->client();
        $user = ['id' => Uuid::fromString('550e8400-e29b-41d4-a716-446655440000')];
        for ($i = 0; $i < 100_000; $i++) {
            $user['f' . $i] = $i;
        }
        $client->getScope()->setUser($user);
        $client->captureMessage('x');
        $event = $this->lastEvent($client);

        self::assertSame('550e8400-e29b-41d4-a716-446655440000', $event['user']['data']['id']);
        self::assertLessThanOrEqual(101, count($event['user']['data']));
    }

    public function test_the_tags_of_the_options_are_in_all_events(): void
    {
        $client = $this->client(['tags' => ['region' => 'mx', 'blue' => true, 'none' => null, 'n' => 5]]);
        self::assertSame([], $this->logged);
        $client->getScope()->setTag('region', 'us')->setTag('own', 'x');
        $client->captureMessage('x');
        self::assertEquals(['region' => 'us', 'own' => 'x', 'blue' => 'true', 'n' => '5'], $this->lastEvent($client)['tags']);

        $client->reset();
        $client->pushScope();
        $client->withScope(static fn(Scope $scope): Scope => $scope->clear());
        $client->captureException(new LogicException('x'));
        self::assertEquals(['region' => 'mx', 'blue' => 'true', 'n' => '5'], $this->lastEvent($client)['tags']);
    }
}
