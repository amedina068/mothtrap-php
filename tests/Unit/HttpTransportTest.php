<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\Http\HttpResponse;
use Mothtrap\Options;
use Mothtrap\SdkLogger;
use Mothtrap\Tests\Support\BrokenStateStore;
use Mothtrap\Tests\Support\FakeHttpClient;
use Mothtrap\Tests\Support\Schema;
use Mothtrap\Time;
use Mothtrap\Transport\HttpTransport;
use Mothtrap\Transport\MemoryStateStore;
use Mothtrap\Transport\SendState;
use Mothtrap\Uuid;
use PHPUnit\Framework\TestCase;

final class HttpTransportTest extends TestCase
{
    private FakeHttpClient $http;

    private SendState $state;

    /** @var list<string> */
    private array $logged = [];

    protected function tearDown(): void
    {
        Time::useClock(null);
    }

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

        return new HttpTransport($options, $this->state, $logger, $this->http);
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
        self::assertSame('1.3', $request['headers']['Mothtrap-Protocol']);
        self::assertArrayNotHasKey('Rustybar-Protocol', $request['headers']);
        self::assertSame('mothtrap.php/0.1.0', $request['headers']['User-Agent']);
        self::assertEqualsWithDelta(2.0, $request['timeout'], 0.2);
        self::assertLessThanOrEqual(2.0, $request['timeout']);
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

    public function test_a_429_drops_the_batch_and_blocks_new_items(): void
    {
        $transport = $this->transport();
        $this->http->queue(FakeHttpClient::error(429, 'rate_limited', ['Retry-After' => '30', 'Mothtrap-Rate-Limits' => '30::key:rate_limited']));
        $transport->send(self::items(1), self::SDK);
        $transport->send(self::items(2), self::SDK);

        self::assertCount(1, $this->http->requests);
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

    /**
     * @return iterable<string, array{?string, ?float}>
     */
    public static function retryAfterValues(): iterable
    {
        yield 'no header' => [null, null];
        yield 'seconds' => ['5', 5.0];
        yield 'zero' => ['0', 0.0];
        yield 'too long' => ['999999999', 3600.0];
        yield 'more digits than an int' => [str_repeat('9', 400), 3600.0];
        yield 'negative' => ['-5', null];
        yield 'a fraction' => ['1.5', null];
        yield 'an exponent' => ['1e3', null];
        yield 'text' => ['soon', null];
        yield 'a relative date of PHP' => ['tomorrow', null];
        yield 'a date' => ['Wed, 16 Dec 2026 10:00:20 GMT', 20.0];
        yield 'a date in the old form' => ['Wednesday, 16-Dec-26 10:00:20 GMT', 20.0];
        yield 'a date of asctime' => ['Wed Dec 16 10:00:20 2026', 20.0];
        yield 'a date in the past' => ['Wed, 16 Dec 2026 09:00:00 GMT', 0.0];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('retryAfterValues')]
    public function test_retry_after_is_whole_seconds_or_an_http_date(?string $header, ?float $seconds): void
    {
        Time::useClock(static fn(): float => 1797415200.0);

        self::assertSame($seconds, HttpTransport::retryAfter($header));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function limitsWithNoTime(): iterable
    {
        yield 'negative Retry-After' => [['Retry-After' => '-5']];
        yield 'Retry-After that is text' => [['Retry-After' => 'soon']];
        yield 'negative rate limit' => [['Mothtrap-Rate-Limits' => '-5::key:rate_limited']];
        yield 'no header' => [[]];
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('limitsWithNoTime')]
    public function test_a_429_with_no_valid_time_blocks_for_60_seconds(array $headers): void
    {
        $now = 1000.0;
        Time::useClock(static function () use (&$now): float {
            return $now;
        });
        $transport = $this->transport();
        $this->http->queue(FakeHttpClient::error(429, 'rate_limited', $headers));
        $transport->send(self::items(1), self::SDK);
        $now += 59;
        $transport->send(self::items(1), self::SDK);
        self::assertCount(1, $this->http->requests);

        $now += 2;
        $transport->send(self::items(1), self::SDK);
        self::assertCount(2, $this->http->requests);
    }

    /**
     * @return iterable<string, array{HttpResponse, int}>
     */
    public static function longLimits(): iterable
    {
        $long = ['Retry-After' => '31536000'];
        yield 'the 429 of a proxy' => [new HttpResponse(429, $long, '<html>'), 3600];
        yield 'the 429 of Mothtrap' => [FakeHttpClient::error(429, 'rate_limited', ['Retry-After' => '7200']), 7200];
        yield 'an entry of one day' => [FakeHttpClient::error(429, 'rate_limited', ['Mothtrap-Rate-Limits' => '86400:event:server:unsupported']), 86400];
        yield 'an entry of one year' => [FakeHttpClient::error(429, 'rate_limited', ['Mothtrap-Rate-Limits' => '31536000::key:rate_limited']), 86400];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('longLimits')]
    public function test_a_long_limit_has_its_maximum(HttpResponse $answer, int $seconds): void
    {
        $now = 1797415200.0;
        Time::useClock(static function () use (&$now): float {
            return $now;
        });
        $transport = $this->transport();
        $this->http->queue($answer);
        $transport->send(self::items(1), self::SDK);
        $now += $seconds - 1;
        self::assertTrue($this->state->isBlocked('event'));
        $now += 2;
        self::assertFalse($this->state->isBlocked('event'));
    }

    public function test_a_429_stops_the_other_batches_of_the_flush(): void
    {
        $transport = $this->transport();
        $this->http->queue(FakeHttpClient::error(429, 'rate_limited', ['Retry-After' => '30']));
        $transport->send(self::items(250), self::SDK);

        self::assertCount(1, $this->http->requests);
        self::assertSame(['event' => 150], $this->state->dropped());
        self::assertFalse($this->state->isPaused());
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

    public function test_a_plain_404_names_the_url_and_an_old_server(): void
    {
        $transport = $this->transport();
        $this->http->queue(new HttpResponse(404, [], 'Not Found'));
        $transport->send(self::items(1), self::SDK);

        self::assertStringContainsString('the URL is wrong, or the Mothtrap server is older than v0.4.0', $this->logged[0]);
    }

    public function test_400_drops_the_batch_with_no_retry(): void
    {
        $transport = $this->transport();
        $this->http->queue(FakeHttpClient::error(400, 'invalid_batch'));
        $transport->send(self::items(1), self::SDK);

        self::assertCount(1, $this->http->requests);
    }

    public function test_a_state_store_that_fails_does_not_throw_and_the_memory_keeps_the_state(): void
    {
        $state = new SendState(new BrokenStateStore());
        $state->disable('invalid_key');
        $state->block([], 10);

        self::assertSame('invalid_key', $state->disabledReason());
        self::assertTrue($state->isBlocked('event'));
    }

    public function test_a_rejected_event_writes_one_line_with_the_cause(): void
    {
        $rejected = static fn(string $code, string $message): array => ['id' => 'x', 'status' => 'rejected', 'error' => ['code' => $code, 'message' => $message]];
        $transport = $this->transport();
        $none = new HttpResponse(422, [], (string) json_encode(['error' => ['code' => 'no_item_accepted'], 'items' => [$rejected('invalid_item', 'The id is not a UUID.')]]));
        $this->http->queue(
            $none,
            $none,
            new HttpResponse(202, [], (string) json_encode(['items' => [['id' => 'x', 'status' => 'accepted'], $rejected('item_too_large', 'Too large.'), $rejected('rate_limited', 'Later.')]])),
        );
        for ($i = 0; $i < 3; $i++) {
            $transport->send(self::items(1), self::SDK);
        }

        self::assertSame([
            '[mothtrap] The server errors.example.com rejected an event with invalid_item (The id is not a UUID). The SDK does not send it again.',
            '[mothtrap] The server errors.example.com rejected an event with item_too_large (Too large). The SDK does not send it again.',
        ], $this->logged);
    }
}
