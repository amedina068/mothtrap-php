<?php

declare(strict_types=1);

namespace Rustybar\Tests\Support;

use Rustybar\Http\HttpClientInterface;
use Rustybar\Http\HttpResponse;
use Rustybar\Http\NetworkException;

/**
 * Answers each request with the next queued answer. With no queued answer,
 * it accepts all items.
 */
final class FakeHttpClient implements HttpClientInterface
{
    /** @var list<HttpResponse|NetworkException> */
    public array $answers = [];

    /** @var list<array{url: string, headers: array<string, string>, body: string, batch: array<string, mixed>, timeout: float, connect_timeout: float}> */
    public array $requests = [];

    public function queue(HttpResponse|NetworkException ...$answers): self
    {
        array_push($this->answers, ...$answers);

        return $this;
    }

    public function post(string $url, array $headers, string $body, float $timeout, float $connectTimeout): HttpResponse
    {
        $raw = ($headers['Content-Encoding'] ?? null) === 'gzip' ? (string) gzdecode($body) : $body;
        /** @var array<string, mixed> $batch */
        $batch = json_decode($raw, true);
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $body, 'batch' => $batch, 'timeout' => $timeout, 'connect_timeout' => $connectTimeout];
        $answer = array_shift($this->answers);
        if ($answer instanceof NetworkException) {
            throw $answer;
        }
        if ($answer !== null) {
            return $answer;
        }
        /** @var list<array{id: string}> $items */
        $items = $batch['items'];

        return self::accepted($items);
    }

    /**
     * @param  list<array{id: string}>  $items
     */
    public static function accepted(array $items, array $headers = []): HttpResponse
    {
        return new HttpResponse(202, $headers, (string) json_encode([
            'protocol' => '1.0',
            'project_id' => 7,
            'accepted' => count($items),
            'rejected' => 0,
            'items' => array_map(static fn(array $item): array => ['id' => $item['id'], 'status' => 'accepted'], $items),
        ]));
    }

    public static function error(int $status, string $code, array $headers = []): HttpResponse
    {
        return new HttpResponse($status, $headers, (string) json_encode(['error' => ['code' => $code, 'message' => 'A test answer.']]));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function items(int $request = 0): array
    {
        /** @var list<array<string, mixed>> $items */
        $items = $this->requests[$request]['batch']['items'] ?? [];

        return $items;
    }
}
