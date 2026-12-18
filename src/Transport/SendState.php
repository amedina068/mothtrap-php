<?php

declare(strict_types=1);

namespace Mothtrap\Transport;

/**
 * The turn-off state and the rate limits of PROTOCOL.md, sections 6 and 7.
 */
final class SendState
{
    public const TURN_OFF_SECONDS = 600;

    /** The longest block of a rate limit or of Retry-After (audit P11). */
    public const MAX_BLOCK_SECONDS = 300;

    private readonly string $disabledKey;

    private readonly string $limitsKey;

    /** @var array<string, int> */
    private array $dropped = [];

    /**
     * @param  string  $namespace  Goes into the key names of the store, so that
     *                             two apps on one cache do not share the state.
     *                             The client uses sha1 of the URL and the key.
     */
    public function __construct(private readonly StateStoreInterface $store, string $namespace = '')
    {
        $prefix = $namespace === '' ? 'mothtrap.' : 'mothtrap.' . $namespace . '.';
        $this->disabledKey = $prefix . 'disabled';
        $this->limitsKey = $prefix . 'limits';
    }

    public function disabledReason(): ?string
    {
        $value = $this->safeGet($this->disabledKey);

        return is_string($value) ? $value : null;
    }

    public function disable(string $reason): void
    {
        $this->safeSet($this->disabledKey, $reason, self::TURN_OFF_SECONDS);
    }

    /**
     * Blocks item types until a time. An empty list blocks all types.
     *
     * @param  list<string>  $types
     */
    public function block(array $types, float $seconds): void
    {
        $seconds = max(0.0, min($seconds, (float) self::MAX_BLOCK_SECONDS));
        $limits = $this->limits();
        $until = microtime(true) + $seconds;
        foreach ($types === [] ? ['*'] : $types as $type) {
            $limits[$type] = max($limits[$type] ?? 0.0, $until);
        }
        $this->safeSet($this->limitsKey, $limits, (int) ceil(max(1.0, $seconds)));
    }

    public function isBlocked(string $type): bool
    {
        $limits = $this->limits();
        $now = microtime(true);

        return ($limits['*'] ?? 0.0) > $now || ($limits[$type] ?? 0.0) > $now;
    }

    public function countDropped(string $type, int $count = 1): void
    {
        $this->dropped[$type] = ($this->dropped[$type] ?? 0) + $count;
    }

    /**
     * The items that the SDK dropped because of a rate limit, by type.
     *
     * @return array<string, int>
     */
    public function dropped(): array
    {
        return $this->dropped;
    }

    /**
     * Reads a Mothtrap-Rate-Limits header and blocks the types in it.
     */
    public function applyRateLimitHeader(?string $header): bool
    {
        if ($header === null || trim($header) === '') {
            return false;
        }
        $applied = false;
        foreach (explode(',', $header) as $entry) {
            $parts = explode(':', trim($entry));
            if (count($parts) < 3 || ! is_numeric($parts[0])) {
                continue;
            }
            $types = array_values(array_filter(explode(';', $parts[1]), static fn(string $type): bool => $type !== ''));
            $this->block($types, (float) $parts[0]);
            $applied = true;
        }

        return $applied;
    }

    /**
     * @return array<string, float>
     */
    private function limits(): array
    {
        $value = $this->safeGet($this->limitsKey);
        if (! is_array($value)) {
            return [];
        }
        $limits = [];
        foreach ($value as $type => $until) {
            if (is_string($type) && is_numeric($until)) {
                $limits[$type] = (float) $until;
            }
        }

        return $limits;
    }

    private function safeGet(string $key): mixed
    {
        try {
            return $this->store->get($key);
        } catch (\Throwable) {
            return null;
        }
    }

    private function safeSet(string $key, mixed $value, int $ttl): void
    {
        try {
            $this->store->set($key, $value, $ttl);
        } catch (\Throwable) {
            // The store failed, for example a cache server is down. The state
            // stays unknown. The next answer of the server sets it again.
        }
    }
}
