<?php

declare(strict_types=1);

namespace Mothtrap\Transport;

use Closure;
use Mothtrap\Http\CurlClient;
use Mothtrap\Http\HttpClientInterface;
use Mothtrap\Http\HttpResponse;
use Mothtrap\Http\NetworkException;
use Mothtrap\Http\StreamClient;
use Mothtrap\Options;
use Mothtrap\SdkLogger;
use Mothtrap\Time;
use Mothtrap\Version;

/**
 * Sends batches to POST /api/ingest/v1/batch and obeys the answers of
 * PROTOCOL.md, sections 6 and 7: the retry rules, Retry-After,
 * Mothtrap-Rate-Limits, the split on 413 and the turn-off state.
 */
final class HttpTransport implements TransportInterface
{
    public const MAX_ITEMS = 100;

    public const MAX_BATCH_BYTES = 5 * 1024 * 1024;

    public const GZIP_OVER = 1024;

    /** The total time of the requests and the waits of one batch (audit P12). */
    public const MAX_RETRY_SECONDS = 15.0;

    private const TURN_OFF_STATUSES = [401, 403, 404, 405];

    private const RETRY_STATUSES = [408, 500, 502, 503, 504];

    private readonly HttpClientInterface $http;

    /** @var Closure(float): void */
    private readonly Closure $sleep;

    /**
     * @param  (Closure(float): void)|null  $sleep  Waits a number of seconds. Tests replace it.
     */
    public function __construct(
        private readonly Options $options,
        private readonly SendState $state,
        private readonly SdkLogger $logger,
        ?HttpClientInterface $http = null,
        ?Closure $sleep = null,
    ) {
        $this->http = $http ?? (function_exists('curl_init') ? new CurlClient() : new StreamClient());
        $this->sleep = $sleep ?? static function (float $seconds): void {
            if ($seconds > 0) {
                usleep((int) round($seconds * 1_000_000));
            }
        };
    }

    public function endpoint(): string
    {
        return rtrim((string) $this->options->url, '/') . '/api/ingest/v1/batch';
    }

    public function send(array $items, array $sdk): array
    {
        try {
            $reason = $this->state->disabledReason();
            if ($reason !== null) {
                return [];
            }
            $ready = [];
            foreach ($items as $item) {
                if ($this->state->isBlocked($item['type'])) {
                    $this->state->countDropped($item['type']);

                    continue;
                }
                $ready[] = $item;
            }
            $results = [];
            foreach ($this->chunks($ready) as $chunk) {
                if ($this->state->disabledReason() !== null) {
                    break;
                }
                array_push($results, ...$this->sendBatch($chunk, $sdk, true));
            }

            return $results;
        } catch (\Throwable $error) {
            $this->logger->error('The transport failed: ' . $error->getMessage());

            return [];
        }
    }

    /**
     * Splits the items into batches of 100 items and 5 MiB of JSON or less.
     *
     * @param  list<array{type: string, id: string, data: array<mixed>}>  $items
     * @return list<list<array{type: string, id: string, data: array<mixed>}>>
     */
    private function chunks(array $items): array
    {
        $chunks = [];
        $current = [];
        $bytes = 0;
        foreach ($items as $item) {
            $size = strlen((string) json_encode($item, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
            if ($current !== [] && (count($current) >= self::MAX_ITEMS || $bytes + $size > self::MAX_BATCH_BYTES)) {
                $chunks[] = $current;
                $current = [];
                $bytes = 0;
            }
            $current[] = $item;
            $bytes += $size;
        }
        if ($current !== []) {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * @param  list<array{type: string, id: string, data: array<mixed>}>  $items
     * @param  array<string, mixed>  $sdk
     * @return list<SendResult>
     */
    private function sendBatch(array $items, array $sdk, bool $canSplit): array
    {
        $ids = array_map(static fn(array $item): string => $item['id'], $items);
        $retries = $this->options->effectiveMode() === 'worker' ? $this->options->maxRetries : 0;
        $attempt = 0;
        $spent = 0.0;
        $canWait = static function (float $wait) use (&$spent): bool {
            return $spent + $wait <= self::MAX_RETRY_SECONDS;
        };

        while (true) {
            $attempt++;
            $body = (string) json_encode(
                ['sent_at' => Time::format(microtime(true)), 'sdk' => $sdk, 'items' => $items],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR,
            );
            $headers = [
                'Authorization' => 'Bearer ' . $this->options->key,
                'Content-Type' => 'application/json',
                'Mothtrap-Protocol' => Version::PROTOCOL,
                'User-Agent' => (is_string($sdk['name'] ?? null) ? $sdk['name'] : Version::SDK_NAME) . '/' . (is_string($sdk['version'] ?? null) ? $sdk['version'] : Version::SDK_VERSION),
            ];
            if ($this->options->compress && strlen($body) > self::GZIP_OVER && function_exists('gzencode')) {
                $compressed = gzencode($body, 6);
                if ($compressed !== false) {
                    $body = $compressed;
                    $headers['Content-Encoding'] = 'gzip';
                }
            }

            $started = microtime(true);
            try {
                $response = $this->http->post($this->endpoint(), $headers, $body, $this->options->timeout, $this->options->connectTimeout);
            } catch (NetworkException $error) {
                $spent += microtime(true) - $started;
                $wait = $this->backoff($attempt);
                if ($attempt <= $retries && $canWait($wait)) {
                    $spent += $wait;
                    ($this->sleep)($wait);

                    continue;
                }
                $this->logger->error('The batch did not reach the server: ' . $error->getMessage());

                return [new SendResult(null, 'network_error', $error->getMessage(), ids: $ids, attempts: $attempt)];
            }

            $spent += microtime(true) - $started;
            $json = $response->json();
            $error = is_array($json['error'] ?? null) ? $json['error'] : [];
            $code = is_string($error['code'] ?? null) ? $error['code'] : null;
            $message = is_string($error['message'] ?? null) ? $error['message'] : null;
            $status = $response->status;

            if ($status === 202 || $status === 422) {
                $this->state->applyRateLimitHeader(self::rateLimitHeader($response));

                return [$this->result($response, $json, $code, $message, $ids, $attempt)];
            }

            if ($status === 429) {
                $wait = self::retryAfter($response->header('retry-after')) ?? 60.0;
                if (! $this->state->applyRateLimitHeader(self::rateLimitHeader($response))) {
                    $this->state->block([], $wait);
                }
                if ($attempt <= $retries && $wait <= $this->options->maxRetryWait && $canWait($wait)) {
                    $spent += $wait;
                    ($this->sleep)($wait);

                    continue;
                }

                return [new SendResult($status, $code ?? 'rate_limited', $message, ids: $ids, attempts: $attempt)];
            }

            if (in_array($status, self::RETRY_STATUSES, true)) {
                $wait = self::retryAfter($response->header('retry-after'));
                $wait = $wait !== null ? min($wait, $this->options->maxRetryWait) : $this->backoff($attempt);
                if ($attempt <= $retries && $canWait($wait)) {
                    $spent += $wait;
                    ($this->sleep)($wait);

                    continue;
                }
                $this->logger->error(sprintf('The server answered %d %s. The SDK dropped the batch.', $status, $code ?? ''));

                return [new SendResult($status, $code, $message, ids: $ids, attempts: $attempt)];
            }

            if (($status === 413 || $code === 'too_many_items') && $canSplit && count($items) > 1) {
                $half = intdiv(count($items), 2);
                $first = new SendResult($status, $code, $message, ids: $ids, attempts: $attempt);

                return [
                    $first,
                    ...$this->sendBatch(array_slice($items, 0, $half), $sdk, false),
                    ...$this->sendBatch(array_slice($items, $half), $sdk, false),
                ];
            }

            if (in_array($status, self::TURN_OFF_STATUSES, true)) {
                $this->state->disable($code ?? (string) $status);
                $this->logger->error(self::turnOffMessage($status, $code, $message));

                return [new SendResult($status, $code, $message, ids: $ids, attempts: $attempt)];
            }

            $this->logger->error(sprintf(
                'The server answered %d%s. The SDK dropped the batch.',
                $status,
                $code !== null ? ' ' . $code : ($json === null ? ' with a body that is not JSON' : ''),
            ));

            return [new SendResult($status, $code, $message, ids: $ids, attempts: $attempt)];
        }
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @param  list<string>  $ids
     */
    private function result(HttpResponse $response, ?array $json, ?string $code, ?string $message, array $ids, int $attempt): SendResult
    {
        $items = [];
        if (is_array($json['items'] ?? null)) {
            foreach ($json['items'] as $item) {
                if (is_array($item)) {
                    /** @var array<string, mixed> $item */
                    $items[] = $item;
                }
            }
        }
        $projectId = is_int($json['project_id'] ?? null) ? $json['project_id'] : null;

        $protocol = $response->header('mothtrap-protocol') ?? $response->header('rustybar-protocol');

        return new SendResult($response->status, $code, $message, $items, $projectId, $ids, $attempt, $protocol);
    }

    /**
     * Reads Mothtrap-Rate-Limits, else Rustybar-Rate-Limits. A server from
     * before the rename sends only the old name.
     */
    private static function rateLimitHeader(HttpResponse $response): ?string
    {
        return $response->header('mothtrap-rate-limits') ?? $response->header('rustybar-rate-limits');
    }

    /**
     * Full jitter: a random wait between 0 and 1, 2, 4 ... seconds, at most 60.
     */
    private function backoff(int $attempt): float
    {
        $max = min(60.0, 2 ** ($attempt - 1));

        return random_int(0, (int) ($max * 1000)) / 1000;
    }

    /**
     * Reads Retry-After: whole seconds, or an HTTP date. The wait is at most
     * 300 seconds (audit P11).
     */
    public static function retryAfter(?string $value): ?float
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $value = trim($value);
        if (is_numeric($value)) {
            $seconds = (float) $value;
        } else {
            $time = strtotime($value);
            if ($time === false) {
                return null;
            }
            $seconds = (float) ($time - time());
        }

        return max(0.0, min($seconds, (float) SendState::MAX_BLOCK_SECONDS));
    }

    private static function turnOffMessage(int $status, ?string $code, ?string $message): string
    {
        $fix = match ($code) {
            'missing_key', 'malformed_key' => 'Set the key option (MOTHTRAP_KEY) to the server key of the project. A server key starts with mts_, or with rbs_ for a key from before the rename.',
            'invalid_key' => 'Copy the current server key from the Keys page of the project.',
            'key_disabled' => 'Turn the key on in the Keys page, or use another key.',
            'key_in_query' => 'Send the server key in the Authorization header.',
            'server_key_in_browser' => 'Use the browser key (mtp_ or rbp_) in the front end.',
            'unknown_version' => 'The server is older than v0.4.0. Upgrade the server.',
            null => $status === 404 ? 'The server is older than v0.4.0, or the URL is wrong.' : 'Read the answer of the server.',
            default => 'Read the answer of the server.',
        };

        return sprintf(
            'The server refused the batch with %d %s%s. The SDK sends nothing more for 10 minutes. %s',
            $status,
            $code ?? '',
            $message !== null ? ' (' . $message . ')' : '',
            $fix,
        );
    }
}
