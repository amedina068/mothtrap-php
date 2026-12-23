<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Integration;

use Mothtrap\Client;
use Mothtrap\Deploy;
use Mothtrap\Http\CurlClient;
use Mothtrap\Http\HttpClientInterface;
use Mothtrap\Http\StreamClient;
use Mothtrap\Level;
use Mothtrap\Options;
use Mothtrap\Scope;
use Mothtrap\Tests\Fixtures\Thrower;
use Mothtrap\Tests\Support\ReferenceServer;
use Mothtrap\Transport\MemoryStateStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Sends real batches to the reference server of contract/server. The server
 * validates each batch against the JSON Schema in strict mode.
 */
final class ReferenceServerTest extends TestCase
{
    protected function setUp(): void
    {
        ReferenceServer::url();
        ReferenceServer::reset();
    }

    /**
     * @return iterable<string, array{HttpClientInterface}>
     */
    public static function httpClients(): iterable
    {
        yield 'curl' => [new CurlClient()];
        yield 'streams' => [new StreamClient()];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function client(HttpClientInterface $http, array $options = []): Client
    {
        return new Client(new Options($options + [
            'url' => ReferenceServer::url(),
            'key' => ReferenceServer::SERVER_KEY,
            'release' => 'shop@2.4.0',
            'environment' => 'testing',
            'http_client' => $http,
            'mode' => 'worker',
            'state_store' => new MemoryStateStore(),
            'logger' => static function (): void {},
        ]));
    }

    #[DataProvider('httpClients')]
    public function test_a_full_event_is_accepted_in_strict_mode(HttpClientInterface $http): void
    {
        $client = $this->client($http, ['attach_stacktrace' => true]);
        $client->configureScope(static function (Scope $scope): void {
            $scope->setUser(['id' => 42])->setTag('tenant', 'acme')->setContext('order', ['id' => 7])->setExtra('cart', ['items' => [1, 2]]);
        });
        $client->addBreadcrumb('first step', 'app', 'user', Level::Info, ['a' => 1]);
        try {
            (new Thrower())->outer();
        } catch (\Throwable $error) {
            $client->captureException($error);
        }
        $client->captureMessage('Order {order} failed', Level::Warning, ['order' => 42]);
        $results = $client->flush();

        self::assertCount(1, $results);
        self::assertSame(202, $results[0]->status, (string) $results[0]->message);
        self::assertSame(2, $results[0]->accepted());
        self::assertSame(1, $results[0]->projectId);
        $events = ReferenceServer::events();
        self::assertCount(2, $events);
        self::assertSame('mothtrap.php', $events[0]['sdk']['name']);
    }

    public function test_a_chain_of_exceptions_is_accepted_in_strict_mode(): void
    {
        $client = $this->client(new CurlClient());
        $client->captureException(new \LogicException('outer', 0, new \RuntimeException('inner')));
        $results = $client->flush();

        self::assertSame(202, $results[0]->status, (string) $results[0]->message);
        $event = ReferenceServer::events()[0]['data'] ?? null;
        self::assertIsArray($event);
        self::assertSame(0, $event['exceptions'][0]['mechanism']['exception_id']);
        self::assertSame(['type' => 'chained', 'handled' => true, 'source' => 'previous', 'exception_id' => 1, 'parent_id' => 0], $event['exceptions'][1]['mechanism']);
    }

    #[DataProvider('httpClients')]
    public function test_a_server_key_from_before_the_rename_is_accepted(HttpClientInterface $http): void
    {
        $client = $this->client($http, ['key' => ReferenceServer::LEGACY_SERVER_KEY]);
        $client->captureMessage('Old key');
        $results = $client->flush();

        self::assertSame(202, $results[0]->status, (string) $results[0]->message);
        self::assertCount(1, ReferenceServer::events());
    }

    #[DataProvider('httpClients')]
    public function test_a_large_batch_goes_as_gzip(HttpClientInterface $http): void
    {
        $client = $this->client($http);
        $client->getScope()->setExtra('text', str_repeat('x', 1000))->setExtra('more', str_repeat('y', 1000));
        $client->captureMessage('large');
        $client->flush();

        $request = ReferenceServer::requests()[0];
        self::assertSame('gzip', $request['headers']['content-encoding']);
        self::assertSame(202, $request['status']);
    }

    #[DataProvider('httpClients')]
    public function test_a_disabled_key_turns_the_client_off(HttpClientInterface $http): void
    {
        $logged = [];
        $client = $this->client($http, [
            'key' => ReferenceServer::DISABLED_SERVER_KEY,
            'logger' => static function (string $message) use (&$logged): void {
                $logged[] = $message;
            },
        ]);
        foreach ([1, 2, 3] as $n) {
            $client->captureMessage('message ' . $n);
            $client->flush();
        }

        self::assertCount(1, ReferenceServer::requests());
        self::assertCount(1, $logged);
        self::assertStringContainsString('key_disabled', $logged[0]);
    }

    #[DataProvider('httpClients')]
    public function test_a_dropped_answer_starts_a_pause_with_no_retry(HttpClientInterface $http): void
    {
        ReferenceServer::faults([['dropResponse' => true]]);
        $client = $this->client($http);
        foreach (['first', 'paused'] as $message) {
            $client->captureMessage($message);
            $client->flush();
        }

        self::assertCount(1, ReferenceServer::requests());
        self::assertTrue($client->state()->isPaused());
        self::assertSame(['event' => 1], $client->state()->dropped());
    }

    #[DataProvider('httpClients')]
    public function test_a_slow_server_costs_at_most_the_timeout(HttpClientInterface $http): void
    {
        ReferenceServer::faults([['delayMs' => 5000]]);
        $client = $this->client($http, ['mode' => 'request', 'timeout' => 1.0, 'connect_timeout' => 0.5]);
        $client->captureMessage('slow');
        $start = microtime(true);
        $client->flush();
        $elapsed = microtime(true) - $start;

        self::assertLessThan(1.5, $elapsed);
    }

    public function test_the_server_rate_limit_stops_new_sends(): void
    {
        ReferenceServer::configure(['rateLimitPerMinute' => 2]);
        $client = $this->client(new CurlClient());
        foreach ([1, 2, 3, 4] as $n) {
            $client->captureMessage('message ' . $n);
            $client->flush();
        }

        $statuses = array_column(ReferenceServer::requests(), 'status');
        self::assertSame([202, 202, 429], $statuses);
        self::assertSame(['event' => 1], $client->state()->dropped());
    }

    #[DataProvider('httpClients')]
    public function test_a_server_of_protocol_1_2_accepts_a_deploy(HttpClientInterface $http): void
    {
        if (! ReferenceServer::acceptsDeploys()) {
            self::markTestSkipped('The pinned mothtrap-protocol tag has no deploy item. Set MOTHTRAP_PROTOCOL_DIR to a checkout of protocol 1.2.');
        }
        $result = $this->client($http)->deploy(new Deploy('shop@2.4.0', 'testing', commit: 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678', repository: 'acme/shop', name: 'ci #1'));

        self::assertTrue($result->ok(), $result->message);
        $deploys = ReferenceServer::deploys();
        self::assertCount(1, $deploys);
        self::assertSame(['sha' => 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678', 'repository' => 'acme/shop'], $deploys[0]['data']['commit']);
        self::assertSame([], ReferenceServer::events());
    }

    public function test_a_server_of_protocol_1_1_refuses_a_deploy_with_a_clear_message(): void
    {
        ReferenceServer::configure(['supportedTypes' => ['event'], 'protocolVersion' => '1.1']);
        $result = $this->client(new CurlClient())->deploy(new Deploy('shop@2.4.0', 'testing'));

        self::assertFalse($result->ok());
        self::assertSame('unsupported_item_type', $result->code);
        self::assertStringContainsString('Mothtrap server v0.6.0 or later', $result->message);
        self::assertStringContainsString('protocol 1.1', $result->message);
    }

    public function test_the_server_refuses_a_deploy_with_a_browser_key_and_the_sdk_never_sends_it(): void
    {
        $result = $this->client(new CurlClient(), ['key' => ReferenceServer::BROWSER_KEY])->deploy(new Deploy('shop@2.4.0', 'testing'));

        self::assertSame('browser_key', $result->code);
        self::assertSame([], ReferenceServer::requests());
    }
}
