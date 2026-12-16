<?php

declare(strict_types=1);

namespace Rustybar\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Rustybar\Event\RequestCollector;
use Rustybar\Options;

final class RequestCollectorTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function server(array $extra = []): array
    {
        return $extra + [
            'REQUEST_METHOD' => 'post',
            'REQUEST_URI' => '/checkout/77?coupon=x#top',
            'HTTPS' => 'on',
            'HTTP_HOST' => 'shop.example.com',
            'HTTP_ACCEPT' => 'text/html',
            'HTTP_USER_AGENT' => 'Mozilla/5.0',
            'HTTP_AUTHORIZATION' => 'Bearer secret',
            'HTTP_COOKIE' => 'session=secret',
            'HTTP_X_CUSTOM' => 'x',
            'HTTP_TRACEPARENT' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01',
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => '20',
            'REMOTE_ADDR' => '203.0.113.9',
        ];
    }

    public function test_it_keeps_only_the_allow_list_and_no_body_by_default(): void
    {
        $data = (new RequestCollector(new Options(['release' => null])))->collect($this->server(), ['coupon' => 'x']);

        self::assertNotNull($data);
        $request = $data['request'];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://shop.example.com/checkout/77', $request['url']);
        self::assertSame(['coupon' => 'x'], $request['query']);
        self::assertSame(['Host', 'Accept', 'User-Agent', 'Content-Type', 'Content-Length'], array_keys($request['headers']));
        self::assertSame('policy', $request['body_omitted']);
        self::assertArrayNotHasKey('body', $request);
        self::assertSame('203.0.113.9', $data['ip']);
    }

    public function test_the_app_can_add_a_header_by_name(): void
    {
        $data = (new RequestCollector(new Options(['release' => null, 'request_headers' => ['X-Custom', 'Authorization']])))->collect($this->server());

        self::assertSame('x', $data['request']['headers']['X-Custom']);
        self::assertSame('Bearer secret', $data['request']['headers']['Authorization']);
    }

    public function test_the_small_policy_reads_a_json_body(): void
    {
        $collector = new RequestCollector(new Options(['release' => null, 'request_body' => 'small']));
        $data = $collector->collect($this->server(), [], [], static fn(): string => '{"name":"Ana"}');

        self::assertSame(['name' => 'Ana'], $data['request']['body']);
        self::assertArrayNotHasKey('body_omitted', $data['request']);
    }

    public function test_a_large_body_is_omitted(): void
    {
        $collector = new RequestCollector(new Options(['release' => null, 'request_body' => 'small']));
        $data = $collector->collect($this->server(['CONTENT_LENGTH' => '20000']), [], [], static fn(): string => '{}');

        self::assertSame('too_large', $data['request']['body_omitted']);
    }

    public function test_a_file_upload_is_never_sent(): void
    {
        $collector = new RequestCollector(new Options(['release' => null, 'request_body' => 'always']));
        $data = $collector->collect($this->server(['CONTENT_TYPE' => 'multipart/form-data; boundary=x']));

        self::assertSame('binary', $data['request']['body_omitted']);
    }

    public function test_a_form_body_comes_from_post(): void
    {
        $collector = new RequestCollector(new Options(['release' => null, 'request_body' => 'always']));
        $data = $collector->collect($this->server(['CONTENT_TYPE' => 'application/x-www-form-urlencoded']), [], ['email' => 'a@b.c']);

        self::assertSame(['email' => 'a@b.c'], $data['request']['body']);
    }

    public function test_it_reads_the_traceparent(): void
    {
        $data = (new RequestCollector(new Options(['release' => null])))->collect($this->server());

        self::assertSame(
            ['trace_id' => '0af7651916cd43dd8448eb211c80319c', 'parent_span_id' => 'b7ad6b7169203331'],
            RequestCollector::trace($data['traceparent']),
        );
        self::assertNull(RequestCollector::trace('garbage'));
    }

    public function test_a_cli_run_has_no_request(): void
    {
        self::assertNull((new RequestCollector(new Options(['release' => null])))->collect([]));
    }
}
