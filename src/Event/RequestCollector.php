<?php

declare(strict_types=1);

namespace Mothtrap\Event;

use Mothtrap\Options;
use Mothtrap\Scrub\Budget;
use Mothtrap\Scrubber;
use Mothtrap\Serializer;

/**
 * Reads the request data of a plain PHP web request from $_SERVER, $_GET and
 * the body. It obeys the header allow list and the body policy of
 * PROTOCOL.md, section 10.
 */
final class RequestCollector
{
    public const SMALL_BODY = 10 * 1024;

    public const LARGE_BODY = 64 * 1024;

    private readonly ?Scrubber $scrubber;

    public function __construct(private readonly Options $options)
    {
        $this->scrubber = $options->scrub ? self::scrubber($options) : null;
    }

    /**
     * @param  array<string, mixed>  $server  $_SERVER
     * @param  array<array-key, mixed>  $query  $_GET
     * @param  array<array-key, mixed>  $post  $_POST
     * @param  (callable(): string)|null  $readBody  Reads the raw body.
     * @return array{request: array<string, mixed>, ip: ?string, traceparent: ?string}|null
     */
    public function collect(array $server, array $query = [], array $post = [], ?callable $readBody = null): ?array
    {
        if (! isset($server['REQUEST_METHOD']) || ! is_string($server['REQUEST_METHOD'])) {
            return null;
        }
        $headers = self::headersFromServer($server);
        $scheme = (! empty($server['HTTPS']) && $server['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $headers['host'] ?? (is_string($server['SERVER_NAME'] ?? null) ? $server['SERVER_NAME'] : 'localhost');
        $uri = is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '/';
        $path = explode('?', explode('#', $uri, 2)[0], 2)[0];

        $request = [
            'method' => strtoupper($server['REQUEST_METHOD']),
            'url' => Serializer::cut($scheme . '://' . $host . $path, 2048, $this->scrubber),
        ];
        $queryData = $this->queryData($query);
        if ($queryData !== []) {
            $request['query'] = $queryData;
        }
        $allowed = $this->filterHeaders($headers);
        if ($allowed !== []) {
            $request['headers'] = $allowed;
        }

        $contentType = strtolower($headers['content-type'] ?? '');
        $length = (int) ($headers['content-length'] ?? 0);
        [$body, $omitted] = $this->body($contentType, $length, $post, $readBody);
        if ($body !== null) {
            $request['body'] = $body;
        }
        if ($omitted !== null) {
            $request['body_omitted'] = $omitted;
        }

        $ip = is_string($server['REMOTE_ADDR'] ?? null) ? $server['REMOTE_ADDR'] : null;

        return ['request' => $request, 'ip' => $ip, 'traceparent' => $headers['traceparent'] ?? null];
    }

    /**
     * Keeps the headers of the allow list. The names are in their usual case,
     * for example User-Agent.
     *
     * @param  array<string, string>  $headers  Names in lowercase.
     * @return array<string, string>
     */
    public function filterHeaders(array $headers): array
    {
        $allowed = $this->options->allowedHeaders();
        $out = [];
        foreach ($headers as $name => $value) {
            $lower = strtolower($name);
            if (in_array($lower, $allowed, true)) {
                $out[self::headerCase($lower)] = Budget::forRequest(fn(): string => Serializer::cut($value, 1024, $this->scrubber));
            }
        }

        return $out;
    }

    /**
     * Reads the query parameters. A nested parameter keeps its key name in
     * the PHP form, for example user[password], so the scrubber can see the
     * key (audit P2). A list of values stays a list. The protocol allows
     * only a string or a list of strings for each key.
     *
     * @param  array<array-key, mixed>  $query
     * @return array<string, string|list<string>>
     */
    public function queryData(array $query): array
    {
        $out = [];
        Budget::forRequest(function () use ($query, &$out): void {
            $this->flattenQuery($query, '', 1, $out);
        });

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $query
     * @param  array<string, string|list<string>>  $out
     */
    private function flattenQuery(array $query, string $prefix, int $depth, array &$out): void
    {
        foreach ($query as $key => $value) {
            if (count($out) >= Serializer::MAX_KEYS) {
                return;
            }
            $name = $prefix === '' ? (string) $key : $prefix . '[' . $key . ']';
            if (is_scalar($value)) {
                $out[$name] = Serializer::cut((string) $value, 1024, $this->scrubber);

                continue;
            }
            if (! is_array($value)) {
                continue;
            }
            if (array_is_list($value) && array_filter($value, 'is_scalar') === $value) {
                $out[$name] = array_map(fn(mixed $item): string => Serializer::cut((string) $item, 1024, $this->scrubber), array_slice($value, 0, Serializer::MAX_KEYS));
            } elseif ($depth < 3) {
                $this->flattenQuery($value, $name, $depth + 1, $out);
            } else {
                $out[$name] = Serializer::TRUNCATED;
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $post
     * @param  (callable(): string)|null  $readBody
     * @return array{0: mixed, 1: ?string}
     */
    public function body(string $contentType, int $length, array $post, ?callable $readBody): array
    {
        $policy = $this->options->requestBody;
        if ($policy === 'never') {
            return [null, 'policy'];
        }
        $limit = $policy === 'small' ? self::SMALL_BODY : self::LARGE_BODY;
        $isJson = str_contains($contentType, 'json');
        $isForm = str_contains($contentType, 'application/x-www-form-urlencoded');
        if (str_contains($contentType, 'multipart/form-data') || (! $isJson && ! $isForm && $length > 0)) {
            return [null, 'binary'];
        }
        if ($length > $limit) {
            return [null, 'too_large'];
        }
        if ($isForm) {
            return $post === [] ? [null, null] : [self::cutBody($post, $this->scrubber), null];
        }
        if ($isJson && $readBody !== null) {
            $raw = $readBody();
            if (strlen($raw) > $limit) {
                return [null, 'too_large'];
            }
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return [self::cutBody($decoded, $this->scrubber), null];
            }

            return [self::cutBody($raw, $this->scrubber), null];
        }

        return [null, 'not_read'];
    }

    /**
     * Cuts a body to the size limits. A text can have a secret in a form that no rule
     * reads, and the word that tells about it after the cut. So the scrubber also looks
     * for such a word in the part that does not go out.
     *
     * @internal
     */
    public static function cutBody(mixed $body, ?Scrubber $scrubber): mixed
    {
        $cut = Budget::forBody(static fn(): mixed => Serializer::value($body, scrubber: $scrubber));

        return $scrubber !== null && is_string($body) && is_string($cut) && $cut !== $body && $cut !== Serializer::TRUNCATED && $scrubber->hasSecretAfter($body, $cut)
            ? Scrubber::FILTERED
            : $cut;
    }

    /**
     * @param  array<string, mixed>  $server
     * @return array<string, string>
     */
    public static function headersFromServer(array $server): array
    {
        $headers = [];
        foreach ($server as $key => $value) {
            if (! is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $headers[strtolower(str_replace('_', '-', $key))] = $value;
            }
        }

        return $headers;
    }

    public static function headerCase(string $name): string
    {
        return implode('-', array_map('ucfirst', explode('-', strtolower($name))));
    }

    /**
     * Reads the W3C traceparent header into the trace object of the event.
     *
     * @return array{trace_id: string, parent_span_id: string}|null
     */
    public static function trace(?string $traceparent): ?array
    {
        if ($traceparent === null || preg_match('/^[0-9a-f]{2}-([0-9a-f]{32})-([0-9a-f]{16})-[0-9a-f]{2}$/', strtolower(trim($traceparent)), $match) !== 1) {
            return null;
        }

        return ['trace_id' => $match[1], 'parent_span_id' => $match[2]];
    }

    public static function scrubber(Options $options): Scrubber
    {
        return new Scrubber($options->scrubFields, $options->scrubAllow);
    }
}
