<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Mothtrap\Client;
use Mothtrap\Deploy;
use Mothtrap\Http\HttpResponse;
use Mothtrap\Http\NetworkException;
use Mothtrap\Mothtrap;
use Mothtrap\Options;
use Mothtrap\Tests\Support\FakeHttpClient;
use Mothtrap\Tests\Support\Schema;
use Mothtrap\Transport\MemoryStateStore;
use Mothtrap\Transport\MemoryTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeployTest extends TestCase
{
    private const SHA = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';

    private FakeHttpClient $http;

    /** @var list<string> */
    private array $logged = [];

    protected function tearDown(): void
    {
        Mothtrap::setClient(null);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function client(array $options = []): Client
    {
        $this->http = new FakeHttpClient();

        return new Client(new Options($options + [
            'url' => 'https://errors.example.com',
            'key' => 'mts_0123456789abcdef0123456789abcdef',
            'release' => 'shop@2.4.0',
            'environment' => 'production',
            'http_client' => $this->http,
            'mode' => 'worker',
            'state_store' => new MemoryStateStore(),
            'register_error_handlers' => false,
            'logger' => function (string $message): void {
                $this->logged[] = $message;
            },
        ]));
    }

    public function test_a_deploy_with_all_fields_makes_a_valid_item(): void
    {
        $deploy = new Deploy(
            release: 'shop@2.4.0',
            environment: 'production',
            commit: self::SHA,
            repository: 'acme/shop',
            name: 'forge #123',
            url: 'https://forge.example.com/deployments/123',
            startedAt: new DateTimeImmutable('2026-12-16T09:58:00', new DateTimeZone('UTC')),
            finishedAt: new DateTimeImmutable('2026-12-16T04:00:00', new DateTimeZone('America/Mexico_City')),
        );

        self::assertSame([
            'release' => 'shop@2.4.0',
            'environment' => 'production',
            'started_at' => '2026-12-16T09:58:00.000Z',
            'finished_at' => '2026-12-16T10:00:00.000Z',
            'commit' => ['sha' => self::SHA, 'repository' => 'acme/shop'],
            'name' => 'forge #123',
            'url' => 'https://forge.example.com/deployments/123',
        ], $deploy->toArray());
    }

    public function test_a_deploy_with_only_the_required_fields_has_no_commit(): void
    {
        $deploy = new Deploy('shop@2.4.0', 'production');

        self::assertSame(['release' => 'shop@2.4.0', 'environment' => 'production'], $deploy->toArray());
    }

    public function test_empty_optional_values_are_left_out(): void
    {
        $deploy = new Deploy(' shop@2.4.0 ', 'production', commit: ' ', repository: '', name: '', url: '');

        self::assertSame(['release' => 'shop@2.4.0', 'environment' => 'production'], $deploy->toArray());
    }

    public function test_an_uppercase_sha_becomes_lowercase(): void
    {
        $deploy = new Deploy('shop@2.4.0', 'production', commit: strtoupper(self::SHA));

        self::assertSame(['sha' => self::SHA], $deploy->toArray()['commit']);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function badDeploys(): iterable
    {
        yield 'no release' => [['release' => ''], 'release'];
        yield 'a long release' => [['release' => str_repeat('r', 201)], 'release'];
        yield 'no environment' => [['environment' => ' '], 'environment'];
        yield 'a long environment' => [['environment' => str_repeat('e', 65)], 'environment'];
        yield 'the SHA HEAD' => [['commit' => 'HEAD'], 'commit SHA'];
        yield 'a short SHA' => [['commit' => 'a1b2c3'], 'commit SHA'];
        yield 'a long SHA' => [['commit' => self::SHA . 'a'], 'commit SHA'];
        yield 'a SHA that is not hex' => [['commit' => 'g1b2c3d4'], 'commit SHA'];
        yield 'a repository URL' => [['commit' => self::SHA, 'repository' => 'https://github.com/acme/shop'], 'owner/name'];
        yield 'a repository with no owner' => [['commit' => self::SHA, 'repository' => 'shop'], 'owner/name'];
        yield 'a repository with no commit' => [['repository' => 'acme/shop'], 'commit SHA'];
        yield 'a long name' => [['name' => str_repeat('n', 201)], 'name'];
        yield 'a URL that is not HTTP' => [['url' => 'ftp://forge.example.com/1'], 'URL'];
        yield 'a long URL' => [['url' => 'https://forge.example.com/' . str_repeat('u', 2048)], 'URL'];
    }

    /**
     * @param  array<string, string>  $fields
     */
    #[DataProvider('badDeploys')]
    public function test_a_bad_value_is_refused_locally(array $fields, string $word): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($word);

        new Deploy(
            $fields['release'] ?? 'shop@2.4.0',
            $fields['environment'] ?? 'production',
            commit: $fields['commit'] ?? null,
            repository: $fields['repository'] ?? null,
            name: $fields['name'] ?? null,
            url: $fields['url'] ?? null,
        );
    }

    public function test_the_client_sends_the_deploy_at_once_and_reports_success(): void
    {
        $client = $this->client();
        $result = $client->deploy(new Deploy('shop@2.4.0', 'production', commit: self::SHA, repository: 'acme/shop'));

        self::assertTrue($result->ok());
        self::assertNull($result->code);
        self::assertSame('The server accepted the deploy.', $result->message);
        self::assertCount(1, $this->http->requests);
        $batch = $this->http->requests[0]['batch'];
        Schema::assertValidDeployBatch($batch);
        self::assertSame('deploy', $batch['items'][0]['type']);
        self::assertSame($result->id, $batch['items'][0]['id']);
        self::assertSame(['sha' => self::SHA, 'repository' => 'acme/shop'], $batch['items'][0]['data']['commit']);
        self::assertSame('1.3', $this->http->requests[0]['headers']['Mothtrap-Protocol']);
        self::assertSame(0, $client->pending());
    }

    public function test_the_deploy_does_not_send_the_buffered_events(): void
    {
        $client = $this->client(['mode' => 'request']);
        $client->captureMessage('Buffered');
        $client->deploy(new Deploy('shop@2.4.0', 'production'));

        self::assertCount(1, $this->http->requests);
        self::assertSame(['deploy'], array_column($this->http->items(), 'type'));
        self::assertSame(1, $client->pending());
    }

    public function test_a_browser_key_is_refused_locally(): void
    {
        foreach (['mtp_fedcba9876543210fedcba9876543210', 'rbp_fedcba9876543210fedcba9876543210'] as $key) {
            $result = $this->client(['key' => $key])->deploy(new Deploy('shop@2.4.0', 'production'));

            self::assertFalse($result->ok());
            self::assertSame('browser_key', $result->code);
            self::assertStringContainsString('server key', $result->message);
            self::assertSame([], $this->http->requests);
        }
    }

    public function test_no_key_is_refused_locally(): void
    {
        $result = $this->client(['key' => null])->deploy(new Deploy('shop@2.4.0', 'production'));

        self::assertFalse($result->ok());
        self::assertSame('missing_url_or_key', $result->code);
        self::assertStringContainsString('MOTHTRAP_KEY', $result->message);
    }

    public function test_a_turned_off_sdk_sends_no_deploy(): void
    {
        $result = $this->client(['enabled' => false])->deploy(new Deploy('shop@2.4.0', 'production'));

        self::assertFalse($result->ok());
        self::assertSame('sdk_disabled', $result->code);
    }

    public function test_an_old_server_gives_a_clear_message(): void
    {
        $client = $this->client();
        $this->http->answers[] = new HttpResponse(422, ['mothtrap-protocol' => '1.1', 'mothtrap-rate-limits' => '86400:deploy:server:unsupported'], '{"protocol":"1.1","project_id":7,"accepted":0,"rejected":1,"error":{"code":"no_item_accepted","message":"No item."},"items":[{"id":"x","status":"rejected","error":{"code":"unsupported_item_type","message":"This server does not accept the item type deploy.","path":"/items/0/type"}}]}');
        $result = $client->deploy(new Deploy('shop@2.4.0', 'production'));

        self::assertFalse($result->ok());
        self::assertSame('unsupported_item_type', $result->code);
        self::assertStringContainsString('Mothtrap server v0.6.0 or later', $result->message);
        self::assertStringContainsString('protocol 1.1', $result->message);
    }

    public function test_a_server_from_before_the_rename_gives_the_same_message(): void
    {
        $client = $this->client();
        $this->http->answers[] = new HttpResponse(422, ['rustybar-protocol' => '1.0'], '{"items":[{"id":"x","status":"rejected","error":{"code":"unsupported_item_type","message":"No."}}],"error":{"code":"no_item_accepted","message":"No item."}}');
        $result = $client->deploy(new Deploy('shop@2.4.0', 'production'));

        self::assertSame('unsupported_item_type', $result->code);
        self::assertStringContainsString('protocol 1.0', $result->message);
    }

    public function test_a_refused_item_gives_its_code_and_message(): void
    {
        $client = $this->client();
        $this->http->answers[] = new HttpResponse(422, [], '{"items":[{"id":"x","status":"rejected","error":{"code":"invalid_item","message":"commit.sha is not a SHA."}}],"error":{"code":"no_item_accepted","message":"No item."}}');
        $result = $client->deploy(new Deploy('shop@2.4.0', 'production'));

        self::assertFalse($result->ok());
        self::assertSame('invalid_item', $result->code);
        self::assertStringContainsString('commit.sha is not a SHA.', $result->message);
    }

    public function test_a_refused_key_gives_the_code_and_the_fix(): void
    {
        $client = $this->client();
        $this->http->answers[] = FakeHttpClient::error(403, 'key_disabled');
        $result = $client->deploy(new Deploy('shop@2.4.0', 'production'));

        self::assertFalse($result->ok());
        self::assertSame('key_disabled', $result->code);
        self::assertStringContainsString('403 key_disabled', $result->message);
        self::assertStringContainsString('Turn the key on', $result->message);
    }

    public function test_a_network_error_is_reported(): void
    {
        $client = $this->client(['mode' => 'request']);
        $this->http->answers[] = new NetworkException('Could not resolve host');
        $result = $client->deploy(new Deploy('shop@2.4.0', 'production'));

        self::assertFalse($result->ok());
        self::assertSame('network_error', $result->code);
        self::assertStringContainsString('Could not resolve host', $result->message);
    }

    public function test_a_blocked_type_is_reported(): void
    {
        $client = $this->client();
        $client->state()->block(['deploy'], 60);
        $result = $client->deploy(new Deploy('shop@2.4.0', 'production'));

        self::assertFalse($result->ok());
        self::assertSame('blocked', $result->code);
        self::assertSame([], $this->http->requests);
    }

    public function test_a_memory_transport_keeps_the_deploy(): void
    {
        $transport = new MemoryTransport();
        $client = new Client(new Options(['url' => 'https://errors.example.com', 'key' => 'mts_0123456789abcdef0123456789abcdef', 'transport' => $transport, 'register_error_handlers' => false]));
        $result = $client->deploy(new Deploy('shop@2.4.0', 'production'));

        self::assertTrue($result->ok());
        self::assertSame('deploy', $transport->batches[0]['items'][0]['type']);
        self::assertSame([], $transport->events());
    }

    public function test_the_global_entry_point_sends_a_deploy(): void
    {
        self::assertSame('no_client', Mothtrap::deploy(new Deploy('shop@2.4.0', 'production'))->code);

        Mothtrap::setClient($this->client());

        self::assertTrue(Mothtrap::deploy(new Deploy('shop@2.4.0', 'production'))->ok());
    }
}
