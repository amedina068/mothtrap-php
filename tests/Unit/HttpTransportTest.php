<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\Http\HttpResponse;
use Mothtrap\Http\NetworkException;
use Mothtrap\Options;
use Mothtrap\SdkLogger;
use Mothtrap\Tests\Support\FakeHttpClient;
use Mothtrap\Tests\Support\Schema;
use Mothtrap\Transport\HttpTransport;
use Mothtrap\Transport\MemoryStateStore;
use Mothtrap\Transport\SendState;
use Mothtrap\Uuid;
use PHPUnit\Framework\TestCase;

final class HttpTransportTest extends TestCase
{
    private FakeHttpClient $http;

    private SendState $state;

    /** @var list<float> */
    private array $waits = [];

    /** @var list<string> */
    private array $logged = [];

    private function transport(array $options = []): HttpTransport
    {
        $this->http = new FakeHttpClient();
        $this->state = new SendState(new MemoryStateStore());
        $options = new Options($options + [
            'url' => 'https://errors.example.com/',
            'key' => 'rbs_0123456789abcdef0123456789abcdef',
            'release' => null,
            'mode' => 'worker',
        ]);
        $logger = new SdkLogger(function (string $message): void {
            $this->logged[] = $message;
        });

        return new HttpTransport($options, $this->state, $logger, $this->http, function (float $seconds): void {
            $this->waits[] = $seconds;
        });
    }

    /**
     * @return list<array{type: string, id: string, data: array<string, mixed>}>
     */
    private static function items(int $count, int $extraBytes = 0): array
    {
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $data = ['timestamp' => '2026-12-16T10:00:00.000Z', 'level' => 'error', 'platform' => 'php', 'message' => ['formatted' => 'Item ' . $i]];
            if ($extraBytes > 0) {
                $data['extra'] = ['text' => str_repeat('x', $extraBytes)];
            }
            $items[] = ['type' => 'event', 'id' => Uuid::v4(), 'data' => $data];
        }

        return $items;
    }

    private const SDK = ['name' => 'mothtrap.php', 'version' => '0.1.0'];

    public function test_it_sends_a_valid_batch_with_the_protocol_headers(): void
    {
        $results = $this->transport()->send(self::items(2), self::SDK);

        self::assertCount(1, $results);
        self::assertTrue($results[0]->ok());
        self::assertSame(2, $results[0]->accepted());
        self::assertSame(7, $results[0]->projectId);
        $request = $this->http->requests[0];
        self::assertSame('https://errors.example.com/api/ingest/v1/batch', $request['url']);
        self::assertSame('Bearer rbs_0123456789abcdef0123456789abcdef', $request['headers']['Authorization']);
        self::assertSame('application/json', $request['headers']['Content-Type']);
        self::assertSame('1.1', $request['headers']['Mothtrap-Protocol']);
        self::assertArrayNotHasKey('Rustybar-Protocol', $request['headers']);
        self::assertSame('mothtrap.php/0.1.0', $request['headers']['User-Agent']);
        self::assertSame(2.0, $request['timeout']);
        self::assertSame(1.0, $request['connect_timeout']);
        Schema::assertValidBatch($request['batch']);
    }

    public function test_a_body_over_1_kib_is_gzip(): void
    {
        $transport = $this->transport();
        $transport->send(self::items(1), self::SDK);
        $transport->send(self::items(1, 2000), self::SDK);

        self::assertArrayNotHasKey('Content-Encoding', $this->http->requests[0]['headers']);
        self::assertSame('gzip', $this->http->requests[1]['headers']['Content-Encoding']);
    }

    public function test_compress_false_sends_plain_json(): void
    {
        $this->transport(['compress' => false])->send(self::items(1, 2000), self::SDK);

        self::assertArrayNotHasKey('Content-Encoding', $this->http->requests[0]['headers']);
    }

    public function test_it_splits_more_than_100_items(): void
    {
        $this->transport()->send(self::items(150), self::SDK);

        self::assertCount(2, $this->http->requests);
        self::assertCount(100, $this->http->items(0));
        self::assertCount(50, $this->http->items(1));
    }

    public function test_a_worker_retries_a_5xx_with_the_same_ids(): void
    {
        $transport = $this->transport();
        $this->http->queue(FakeHttpClient::error(503, 'cannot_store'), FakeHttpClient::error(500, 'internal_error'));
        $results = $transport->send(self::items(1), self::SDK);

        self::assertCount(3, $this->http->requests);
        self::assertSame($this->http->items(0)[0]['id'], $this->http->items(2)[0]['id']);
        self::assertTrue($results[0]->ok());
        self::assertSame(3, $results[0]->attempts);
        self::assertCount(2, $this->waits);
        self::assertLessThanOrEqual(1.0, $this->waits[0]);
        self::assertLessThanOrEqual(2.0, $this->waits[1]);
    }

    public function test_a_worker_stops_after_3_retries(): void
    {
        $transport = $this->transport();
        $this->http->queue(...array_fill(0, 4, FakeHttpClient::error(503, 'cannot_store')));
        $results = $transport->send(self::items(1), self::SDK);

        self::assertCount(4, $this->http->requests);
        self::assertSame(503, $results[0]->status);
        self::assertStringContainsString('dropped the batch', $this->logged[0]);
    }

    public function test_a_web_request_sends_one_time_with_no_retry(): void
    {
        $transport = $this->transport(['mode' => 'request']);
        $this->http->queue(FakeHttpClient::error(503, 'cannot_store'));
        $transport->send(self::items(1), self::SDK);

        self::assertCount(1, $this->http->requests);
        self::assertSame([], $this->waits);
    }

    public function test_a_network_error_is_retried(): void
    {
        $transport = $this->transport();
        $this->http->queue(new NetworkException('Connection reset'));
        $results = $transport->send(self::items(1), self::SDK);

        self::assertCount(2, $this->http->requests);
        self::assertTrue($results[0]->ok());
    }

    public function test_429_waits_for_retry_after_and_then_sends_again(): void
    {
        $transport = $this->transport();
        $this->http->queue(FakeHttpClient::error(429, 'rate_limited', ['Retry-After' => '2', 'Mothtrap-Rate-Limits' => '2::key:rate_limited']));
        $results = $transport->send(self::items(1), self::SDK);

        self::assertSame([2.0], $this->waits);
        self::assertCount(2, $this->http->requests);
        self::assertTrue($results[0]->ok());
    }

    public function test_a_long_retry_after_drops_the_batch_and_blocks_new_items(): void
    {
        $transport = $this->transport();
        $this->http->queue(FakeHttpClient::error(429, 'rate_limited', ['Retry-After' => '30', 'Mothtrap-Rate-Limits' => '30::key:rate_limited']));
        $transport->send(self::items(1), self::SDK);
        $transport->send(self::items(2), self::SDK);

        self::assertCount(1, $this->http->requests);
        self::assertSame([], $this->waits);
        self::assertSame(['event' => 2], $this->state->dropped());
    }

    public function test_the_rate_limit_header_from_before_the_rename_still_blocks_new_items(): void
    {
        $transport = $this->transport();
        $this->http->queue(FakeHttpClient::error(429, 'rate_limited', ['Retry-After' => '30', 'Rustybar-Rate-Limits' => '30:event:key:rate_limited']));
        $transport->send(self::items(1), self::SDK);
        $transport->send(self::items(2), self::SDK);

        self::assertCount(1, $this->http->requests);
        self::assertSame(['event' => 2], $this->state->dropped());
    }

    public function test_the_new_rate_limit_header_wins_over_the_old_one(): void
    {
        $transport = $this->transport();
        $this->http->queue(new HttpResponse(202, [
            'Mothtrap-Rate-Limits' => '60:event:key:rate_limited',
            'Rustybar-Rate-Limits' => '60:log:key:rate_limited',
        ], (string) json_encode(['items' => []])));
        $transport->send(self::items(1), self::SDK);

        self::assertTrue($this->state->isBlocked('event'));
        self::assertFalse($this->state->isBlocked('log'));
    }

    public function test_retry_after_can_be_an_http_date(): void
    {
        $wait = HttpTransport::retryAfter(gmdate('D, d M Y H:i:s \G\M\T', time() + 20));

        self::assertNotNull($wait);
        self::assertEqualsWithDelta(20.0, $wait, 2.0);
        self::assertSame(5.0, HttpTransport::retryAfter('5'));
        self::assertNull(HttpTransport::retryAfter('not a date'));
    }

    public function test_an_unsupported_type_is_blocked_for_the_time_of_the_header(): void
    {
        $transport = $this->transport();
        $this->http->queue(new HttpResponse(422, ['Mothtrap-Rate-Limits' => '86400:event:server:unsupported'], (string) json_encode(['error' => ['code' => 'no_item_accepted'], 'items' => []])));
        $transport->send(self::items(1), self::SDK);
        $transport->send(self::items(1), self::SDK);

        self::assertCount(1, $this->http->requests);
        self::assertTrue($this->state->isBlocked('event'));
        self::assertFalse($this->state->isBlocked('deploy'));
    }

    public function test_413_splits_the_batch_one_time(): void
    {
        $transport = $this->transport();
        $this->http->queue(FakeHttpClient::error(413, 'body_too_large'), FakeHttpClient::error(413, 'body_too_large'));
        $results = $transport->send(self::items(4), self::SDK);

        self::assertCount(3, $this->http->requests);
        self::assertCount(2, $this->http->items(1));
        self::assertCount(2, $this->http->items(2));
        self::assertSame([413, 413, 202], array_map(static fn($result) => $result->status, $results));
    }

    public function test_413_with_one_item_drops_it(): void
    {
        $transport = $this->transport();
        $this->http->queue(FakeHttpClient::error(413, 'body_too_large'));
        $transport->send(self::items(1), self::SDK);

        self::assertCount(1, $this->http->requests);
    }

    /**
     * @return iterable<array{int, string}>
     */
    public static function turnOffAnswers(): iterable
    {
        yield [401, 'missing_key'];
        yield [401, 'malformed_key'];
        yield [403, 'invalid_key'];
        yield [403, 'key_disabled'];
        yield [403, 'server_key_in_browser'];
        yield [404, 'unknown_version'];
        yield [405, 'method_not_allowed'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('turnOffAnswers')]
    public function test_a_refused_key_turns_the_client_off(int $status, string $code): void
    {
        $transport = $this->transport();
        $this->http->queue(FakeHttpClient::error($status, $code));
        $transport->send(self::items(1), self::SDK);
        $transport->send(self::items(1), self::SDK);
        $transport->send(self::items(1), self::SDK);

        self::assertCount(1, $this->http->requests);
        self::assertSame($code, $this->state->disabledReason());
        self::assertCount(1, $this->logged);
        self::assertStringContainsString((string) $status, $this->logged[0]);
    }

    public function test_a_plain_404_names_an_old_server(): void
    {
        $transport = $this->transport();
        $this->http->queue(new HttpResponse(404, [], 'Not Found'));
        $transport->send(self::items(1), self::SDK);

        self::assertStringContainsString('older than v0.4.0', $this->logged[0]);
    }

    public function test_an_html_answer_drops_the_batch_and_logs_one_error(): void
    {
        $transport = $this->transport();
        $this->http->queue(new HttpResponse(200, ['Content-Type' => 'text/html'], '<html></html>'));
        $transport->send(self::items(1), self::SDK);

        self::assertCount(1, $this->http->requests);
        self::assertStringContainsString('not JSON', $this->logged[0]);
        self::assertNull($this->state->disabledReason());
    }

    public function test_400_drops_the_batch_with_no_retry(): void
    {
        $transport = $this->transport();
        $this->http->queue(FakeHttpClient::error(400, 'invalid_batch'));
        $transport->send(self::items(1), self::SDK);

        self::assertCount(1, $this->http->requests);
    }

    public function test_a_state_store_that_fails_does_not_throw(): void
    {
        $state = new SendState(new class implements \Mothtrap\Transport\StateStoreInterface {
            public function get(string $key): mixed
            {
                throw new \RuntimeException('cache down');
            }

            public function set(string $key, mixed $value, int $ttlSeconds): void
            {
                throw new \RuntimeException('cache down');
            }
        });
        $state->disable('invalid_key');
        $state->block([], 10);

        self::assertNull($state->disabledReason());
        self::assertFalse($state->isBlocked('event'));
    }
}
