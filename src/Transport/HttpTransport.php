<?php

declare(strict_types=1);

namespace Mothtrap\Transport;

use Closure;
use Generator;
use Mothtrap\Http\CurlClient;
use Mothtrap\Http\HttpClientInterface;
use Mothtrap\Http\HttpResponse;
use Mothtrap\Http\NetworkException;
use Mothtrap\Http\StreamClient;
use Mothtrap\Options;
use Mothtrap\Scrubber;
use Mothtrap\SdkLogger;
use Mothtrap\Time;
use Mothtrap\Version;

/**
 * Sends batches to POST /api/ingest/v1/batch with the rules of the app path
 * (PROTOCOL.md, sections 6 and 7). PHP sends on the thread of the app, so
 * each wait of the SDK is a wait of the app. Thus the transport tries one
 * time, never sleeps, and gives all the batches of one flush one time limit.
 * A send that fails, or a slow send, starts an outage pause.
 *
 * @phpstan-type Item array{type: string, id: string, data: array<mixed>}
 */
final class HttpTransport implements TransportInterface
{
    public const MAX_ITEMS = 100;

    public const MAX_BATCH_BYTES = 5 * 1024 * 1024;

    public const GZIP_OVER = 1024;

    /** A flush that takes more time than this starts a pause, also when the server accepts it. */
    public const SLOW_SECONDS = 1.0;

    /** The longest Retry-After, in seconds, of an answer with no Mothtrap error code, for example of a proxy. */
    public const MAX_FOREIGN_RETRY_AFTER = 3600;

    /** With less time than this, the transport does not start one more request. */
    private const MIN_SECONDS = 0.05;

    private const TURN_OFF_STATUSES = [401, 403, 404, 405];

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;

    private readonly HttpClientInterface $http;

    private readonly LossLog $losses;

    /** The end of the time limit of the flush, in Time::ticks(). */
    private float $deadline = 0.0;

    /** False for a command of a user: a failure starts no pause. */
    private bool $canPause = true;

    /** True after a failure that starts a pause. */
    private bool $failed = false;

    /** True when the other batches of the flush must not go out. */
    private bool $stopped = false;

    /** The items of the flush that the server answered. */
    private int $answered = 0;

    /**
     * Writes the log line of the failure, with the number of lost items. The
     * number is known at the end of the flush.
     *
     * @var (Closure(int): void)|null
     */
    private ?Closure $report = null;

    public function __construct(
        private readonly Options $options,
        private readonly SendState $state,
        private readonly SdkLogger $logger,
        ?HttpClientInterface $http = null,
        ?LossLog $losses = null,
    ) {
        $this->losses = $losses ?? new LossLog($state, $logger, $options->host(), $options->isLongProcess());
        $this->http = $http ?? (CurlClient::isAvailable() ? new CurlClient() : new StreamClient());
    }

    public function endpoint(): string
    {
        return rtrim((string) $this->options->url, '/') . '/api/ingest/v1/batch';
    }

    public function send(array $items, array $sdk): array
    {
        return $this->flush($items, $sdk, true);
    }

    /**
     * Sends for an explicit command of a user, for example a deploy. It
     * ignores the outage pause and the refusals that other processes saw. A
     * failure starts no pause. If the server answers, the pause ends.
     *
     * @param  list<Item>  $items
     * @param  array<string, mixed>  $sdk
     * @return list<SendResult>
     */
    public function sendNow(array $items, array $sdk): array
    {
        return $this->flush($items, $sdk, false);
    }

    /**
     * @param  list<Item>  $items
     * @param  array<string, mixed>  $sdk
     * @return list<SendResult>
     */
    private function flush(array $items, array $sdk, bool $canPause): array
    {
        $started = Time::ticks();
        $this->deadline = $started + $this->options->timeout;
        $this->canPause = $canPause;
        $this->failed = false;
        $this->stopped = false;
        $this->answered = 0;
        $this->report = null;
        $total = 0;
        try {
            if ($this->state->disabledReason(! $canPause) !== null) {
                $this->drop($items);

                return [];
            }
            $items = $this->withoutBlocked($items);
            if ($items === []) {
                return [];
            }
            if ($canPause && ! $this->state->startSend()) {
                $this->drop($items);

                return [];
            }
            $results = [];
            $sent = 0;
            $total = count($items);
            $this->losses->sendStarts();
            foreach ($this->chunks($items) as $chunk) {
                $sent += count($chunk);
                array_push($results, ...$this->sendBatch($chunk, $sdk, true));
                $seconds = Time::ticks() - $started;
                if (! $this->failed && $canPause && $seconds > self::SLOW_SECONDS) {
                    $this->pause(sprintf('the server is slow, one send took %.1f seconds (the limit is %d second)', $seconds, self::SLOW_SECONDS));
                }
                if (! $this->failed) {
                    $canPause ? $this->state->answered() : $this->state->endPause();
                }
                if ($this->stopped) {
                    // The items that wait are old after the pause.
                    $this->drop(array_slice($items, $sent));
                    break;
                }
            }

            return $results;
        } catch (\Throwable $error) {
            $this->logger->error('The transport failed: ' . $error->getMessage());

            return [];
        } finally {
            if ($this->report !== null) {
                ($this->report)($total - $this->answered);
                $this->report = null;
            }
            // Another answer can also have a rate limit for the next items.
            $this->losses->rateLimit(0);
            $this->losses->sendEnds();
            if ($this->http instanceof CurlClient) {
                $this->http->releaseInCli();
            }
        }
    }

    /**
     * @param  list<Item>  $items
     */
    private function drop(array $items): void
    {
        foreach ($items as $item) {
            $this->state->countDropped($item['type']);
        }
        // The line of a failed send has the number of all its lost items.
        if ($items !== [] && $this->report === null) {
            $this->losses->dropped($items[0]['type']);
        }
    }

    /**
     * Removes and counts the items of the blocked types.
     *
     * @param  list<Item>  $items
     * @return list<Item>
     */
    private function withoutBlocked(array $items): array
    {
        $ready = [];
        foreach ($items as $item) {
            if ($this->state->isBlocked($item['type'], ! $this->canPause)) {
                $this->drop([$item]);
            } else {
                $ready[] = $item;
            }
        }

        return $ready;
    }

    /**
     * Gives batches of 100 items and 5 MiB of JSON or less. It makes the
     * JSON of a batch only when the batch goes out.
     *
     * @param  list<Item>  $items
     * @return Generator<int, non-empty-list<array{type: string, id: string, json: string}>>
     */
    private function chunks(array $items): Generator
    {
        $chunk = [];
        $bytes = 0;
        foreach ($items as $item) {
            $json = (string) json_encode($item, self::JSON_FLAGS);
            if ($chunk !== [] && (count($chunk) >= self::MAX_ITEMS || $bytes + strlen($json) > self::MAX_BATCH_BYTES)) {
                yield $chunk;
                $chunk = [];
                $bytes = 0;
            }
            $chunk[] = ['type' => $item['type'], 'id' => $item['id'], 'json' => $json];
            $bytes += strlen($json);
        }
        if ($chunk !== []) {
            yield $chunk;
        }
    }

    /**
     * Sends one batch, one time.
     *
     * @param  non-empty-list<array{type: string, id: string, json: string}>  $items
     * @param  array<string, mixed>  $sdk
     * @return list<SendResult>
     */
    private function sendBatch(array $items, array $sdk, bool $canSplit): array
    {
        $ids = array_column($items, 'id');
        $body = substr((string) json_encode(['sent_at' => Time::format(Time::now()), 'sdk' => $sdk], self::JSON_FLAGS), 0, -1)
            . ',"items":[' . implode(',', array_column($items, 'json')) . ']}';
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

        $timeout = $this->deadline - Time::ticks();
        if ($timeout < self::MIN_SECONDS) {
            $this->pause('the time limit of the send ended before the last batch');

            return [new SendResult(null, 'network_error', 'The time limit of the send ended.', ids: $ids)];
        }
        $started = Time::ticks();
        try {
            $response = $this->http->post($this->endpoint(), $headers, $body, $timeout, min($this->options->connectTimeout, $timeout));
        } catch (NetworkException $error) {
            $message = str_replace((string) $this->options->key, Scrubber::FILTERED, $error->getMessage());
            $this->pause('network error, ' . rtrim($message, '.'));

            return [new SendResult(null, 'network_error', $message, ids: $ids, seconds: Time::ticks() - $started)];
        }

        $seconds = Time::ticks() - $started;
        $status = $response->status;
        $json = $response->json();
        $error = is_array($json['error'] ?? null) ? $json['error'] : [];
        $code = is_string($error['code'] ?? null) ? $error['code'] : null;
        $message = is_string($error['message'] ?? null) ? $error['message'] : null;
        $limited = $this->state->applyRateLimitHeader(self::rateLimitHeader($response));

        if (($status === 413 || $code === 'too_many_items') && $canSplit && count($items) > 1) {
            $results = [new SendResult($status, $code, $message, ids: $ids, seconds: $seconds)];
            foreach (array_chunk($items, intdiv(count($items) + 1, 2)) as $half) {
                // The halves are not a retry. They use the time limit of the flush.
                if ($this->stopped) {
                    foreach ($half as $item) {
                        $this->state->countDropped($item['type']);
                    }
                } else {
                    array_push($results, ...$this->sendBatch($half, $sdk, false));
                }
            }

            return $results;
        }

        $isMothtrap = is_array($json['items'] ?? null) && array_is_list($json['items']);
        if ($status === 422 || ($status >= 200 && $status < 300 && $isMothtrap)) {
            $this->answered += count($items);
            $this->logRejection($status, $code, $message, is_array($json['items'] ?? null) ? $json['items'] : []);
        }
        $retryAfter = self::retryAfter($response->header('retry-after'), $code !== null ? SendState::MAX_WAIT_SECONDS : self::MAX_FOREIGN_RETRY_AFTER);
        match (true) {
            $status === 422, $status >= 200 && $status < 300 && $isMothtrap => null,
            $status < 400 => $this->pause(self::foreignAnswer($response), $retryAfter ?? 0.0),
            $status === 429 => $this->limited($limited, $retryAfter),
            $status === 408, $status >= 500 => $this->pause(sprintf('the server answered %d%s', $status, $code !== null ? ' ' . $code : ''), $retryAfter ?? 0.0),
            in_array($status, self::TURN_OFF_STATUSES, true) => $code !== null
                ? $this->turnOff($status, $code, $message)
                : $this->pause(sprintf('the answer %d has no Mothtrap error code, %s', $status, $status === 404 ? 'so the URL is wrong, or the Mothtrap server is older than v0.4.0' : 'for example it comes from a proxy or a firewall'), $retryAfter ?? 0.0),
            default => $this->logger->error(sprintf('The server answered %d%s. The SDK dropped the batch.', $status, $code !== null ? ' ' . $code : '')),
        };

        return [$this->result($response, $json, $status === 429 ? $code ?? 'rate_limited' : $code, $message, $ids, $seconds)];
    }

    /**
     * Starts an outage pause and stops the flush. The processes that fail at
     * the same time write one log line together.
     */
    private function pause(string $cause, float $retryAfter = 0.0): void
    {
        $this->failed = $this->stopped = true;
        if (! $this->canPause) {
            $this->logger->error(sprintf('The send to %s failed: %s.', $this->options->host(), $cause));

            return;
        }
        $seconds = $this->state->startPause($retryAfter, $cause);
        $this->report = fn(int $lost) => $this->losses->pause($seconds, $cause, $lost);
    }

    /**
     * Describes a 2xx or a 3xx with no Mothtrap body. For a redirect, it has
     * the host of the Location, and no other part, because a URL can have a
     * secret.
     */
    private static function foreignAnswer(HttpResponse $response): string
    {
        $text = sprintf('the answer %d is not from Mothtrap, for example it is the page of a proxy', $response->status);
        if ($response->status >= 300) {
            $host = parse_url($response->header('location') ?? '', PHP_URL_HOST);
            $text = sprintf('the server answered %d, a redirect%s. The SDK does not follow it', $response->status, is_string($host) ? ' to ' . $host : '');
        }

        return $text;
    }

    /**
     * Without a line in the log, a rejected event is lost and the app does not
     * know it. A rate limit has its own line. For a deploy, the command shows
     * the cause.
     *
     * @param  array<mixed>  $items
     */
    private function logRejection(int $status, ?string $code, ?string $message, array $items): void
    {
        $causes = [];
        foreach ($items as $item) {
            if (is_array($item) && ($item['status'] ?? null) === 'rejected') {
                $error = is_array($item['error'] ?? null) ? $item['error'] : [];
                $name = is_string($error['code'] ?? null) ? $error['code'] : 'rejected';
                $causes[$name] ??= is_string($error['message'] ?? null) ? $error['message'] : null;
            }
        }
        if ($causes === [] && $status === 422) {
            $causes[$code ?? 'rejected'] = $message;
        }
        unset($causes['rate_limited']);
        foreach ($this->canPause ? $causes : [] as $name => $text) {
            $this->logger->setup(sprintf(
                'The server %s rejected an event with %s%s. The SDK does not send it again.',
                $this->options->host(),
                $name,
                $text !== null ? ' (' . rtrim($text, '.') . ')' : '',
            ), 'rejected.' . $name);
        }
    }

    private function turnOff(int $status, string $code, ?string $message): void
    {
        $this->stopped = true;
        $first = $this->state->disable($code);
        $text = self::turnOffMessage($this->options->host(), $status, $code, $message);
        $this->report = fn(int $lost) => $this->losses->turnOff($first, $text, $lost);
    }

    /**
     * A 429 blocks the types of Mothtrap-Rate-Limits. With no such header, it
     * blocks all types for Retry-After, or for 60 seconds.
     */
    private function limited(bool $hasLimits, ?float $retryAfter): void
    {
        $this->stopped = true;
        if (! $hasLimits) {
            $this->state->block([], max(1.0, $retryAfter ?? 60.0));
        }
        $this->report = $this->losses->rateLimit(...);
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @param  list<string>  $ids
     */
    private function result(HttpResponse $response, ?array $json, ?string $code, ?string $message, array $ids, float $seconds): SendResult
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

        return new SendResult($response->status, $code, $message, $items, $projectId, $ids, $protocol, $seconds);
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
     * Reads Retry-After: whole seconds of 0 or more, or an HTTP date. Another
     * value is the same as no header. The wait is at most $max seconds
     * (audit P11).
     */
    public static function retryAfter(?string $value, float $max = self::MAX_FOREIGN_RETRY_AFTER): ?float
    {
        $value = trim($value ?? '');
        if (preg_match('/^\d+$/', $value) === 1) {
            return min((float) $value, $max);
        }
        // The three forms of a date in RFC 9110, section 5.6.7.
        foreach (['D, d M Y H:i:s \G\M\T', 'l, d-M-y H:i:s \G\M\T', 'D M j H:i:s Y'] as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, preg_replace('/ {2,}/', ' ', $value) ?? '', new \DateTimeZone('UTC'));
            if ($date !== false) {
                return max(0.0, min($date->getTimestamp() - Time::now(), $max));
            }
        }

        return null;
    }

    private static function turnOffMessage(string $host, int $status, string $code, ?string $message): string
    {
        $fix = match ($code) {
            'missing_key', 'malformed_key' => 'Set the key option (MOTHTRAP_KEY) to the server key of the project. A server key starts with mts_, or with rbs_ for a key from before the rename.',
            'invalid_key' => 'Copy the current server key from the Keys page of the project.',
            'key_disabled' => 'Turn the key on in the Keys page, or use another key.',
            'key_in_query' => 'Send the server key in the Authorization header.',
            'server_key_in_browser' => 'Use the browser key (mtp_ or rbp_) in the front end.',
            'unknown_version' => 'The server is older than v0.4.0. Upgrade the server.',
            default => 'Read the answer of the server.',
        };

        return sprintf(
            'The server %s refused the batch with %d %s%s. The SDK sends nothing more for 10 minutes. %s',
            $host,
            $status,
            $code,
            $message !== null ? ' (' . $message . ')' : '',
            $fix,
        );
    }
}
