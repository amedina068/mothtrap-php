<?php

declare(strict_types=1);

namespace Mothtrap\Transport;

use Closure;
use Mothtrap\Time;

/**
 * The outage pause, the turn-off state and the rate limits of PROTOCOL.md,
 * sections 6 and 7.
 *
 * All the processes of the app share the state through the store. The state
 * also keeps a copy in the memory of the process. The copy answers first, so
 * a process in a pause does not read the store, and a store with a fault does
 * not end the pause of a process.
 */
final class SendState
{
    public const TURN_OFF_SECONDS = 600;

    public const PAUSE_SECONDS = 60.0;

    /** The longest pause and the longest block: the one day of an unsupported item type (audit P11). */
    public const MAX_WAIT_SECONDS = 86400;

    /**
     * The time that one process has for the probe. If it ends with no
     * result, another process can send a probe after this time.
     */
    public const PROBE_SECONDS = 15;

    /**
     * Many requests can fail at the same time. In this time after the start of
     * a pause, one of them writes the log line. A request takes 2 seconds at
     * most.
     */
    private const START_SECONDS = 5;

    /** The process reads one key of the store one time in this time. */
    public const READ_SECONDS = 1.0;

    /** A store that needs more time than this for one call is slow. */
    public const SLOW_STORE_SECONDS = 0.1;

    /** After a fault or a slow call, the process does not use the store for this time. */
    public const STORE_REST_SECONDS = 60.0;

    /** How long the store keeps the end of a pause and the end of an outage. */
    private const REMEMBER_SECONDS = 86400;

    private readonly string $prefix;

    private readonly MemoryStateStore $memory;

    /** @var array<string, array{0: mixed, 1: float}> The last value of each key in the store, and the time of the read. */
    private array $reads = [];

    private float $storeRestsUntil = 0.0;

    private bool $probing = false;

    /** @var array<string, int> */
    private array $dropped = [];

    /**
     * @param  string  $namespace  Goes into the key names of the store, so that
     *                             two apps on one cache do not share the state.
     *                             The client uses sha1 of the URL and the key.
     * @param  float  $pauseSeconds  The length of the outage pause.
     */
    public function __construct(
        private readonly StateStoreInterface $store,
        string $namespace = '',
        private readonly float $pauseSeconds = self::PAUSE_SECONDS,
    ) {
        $this->prefix = $namespace === '' ? 'mothtrap.' : 'mothtrap.' . $namespace . '.';
        $this->memory = new MemoryStateStore();
    }

    /**
     * True when the SDK must drop a new item of the type now. The client
     * calls it before it builds an event, so it must cost very little.
     */
    public function mustDrop(string $type): bool
    {
        return $this->isPaused() || $this->disabledReason() !== null || $this->isBlocked($type);
    }

    /**
     * @param  bool  $ownOnly  Reads only what this process saw. A command of a user can come after a correction of the key.
     */
    public function disabledReason(bool $ownOnly = false): ?string
    {
        $value = $this->memory->get($this->prefix . 'disabled') ?? ($ownOnly ? null : $this->read('disabled'));

        return is_string($value) ? $value : null;
    }

    public function disable(string $reason): void
    {
        $this->write('disabled', $reason, self::TURN_OFF_SECONDS);
    }

    /**
     * True during an outage pause. False when the pause is over, also when
     * no process sent the probe yet.
     */
    public function isPaused(): bool
    {
        return $this->pauseEnd() > Time::now();
    }

    /**
     * Asks for one flush. Returns false during a pause. After a pause, it
     * returns true for one process: its next request is the probe.
     */
    public function startSend(): bool
    {
        $this->probing = false;
        $end = $this->pauseEnd(true);
        if ($end === 0.0) {
            return true;
        }
        if ($end > Time::now()) {
            return false;
        }
        // The key has the end of the pause, so each pause has its own probe.
        $this->probing = $this->claim('probe.' . (int) round($end * 1000), self::PROBE_SECONDS);

        return $this->probing;
    }

    /**
     * Starts a pause. The longer of the pause and of Retry-After wins. A
     * second start never makes an active pause shorter.
     *
     * @return float|null The seconds of the pause, or null when another process already started one.
     */
    public function startPause(float $retryAfter = 0.0): ?float
    {
        $this->probing = false;
        $now = Time::now();
        $seconds = max($this->pauseSeconds, min($retryAfter, (float) self::MAX_WAIT_SECONDS));
        $current = max($this->pauseEnd(), self::endOf($this->read('outage', true)));
        if ($current > $now && $current >= $now + $seconds) {
            return null;
        }
        $this->write('outage', ['until' => $now + $seconds, 'seconds' => $seconds], (int) ceil($seconds) + self::REMEMBER_SECONDS);

        $first = $current <= $now && $this->claim('start', (int) max(1.0, min((float) self::START_SECONDS, $this->pauseSeconds)));

        return $first ? $seconds : null;
    }

    /**
     * The server gave an answer that starts no pause. If the request was the
     * probe, normal operation starts again.
     */
    public function answered(): void
    {
        if ($this->probing) {
            $this->endPause();
        }
    }

    public function endPause(): void
    {
        $this->probing = false;
        if ($this->pauseEnd(true) === 0.0) {
            return;
        }
        $this->write('outage', false, self::REMEMBER_SECONDS);
        $this->memory->forget($this->prefix . 'outage');
    }

    /**
     * Blocks item types until a time. An empty list blocks all types.
     *
     * @param  list<string>  $types
     */
    public function block(array $types, float $seconds): void
    {
        $seconds = max(0.0, min($seconds, (float) self::MAX_WAIT_SECONDS));
        $limits = self::validLimits($this->read('limits', true), $this->memory->get($this->prefix . 'limits'));
        $until = Time::now() + $seconds;
        foreach ($types === [] ? ['*'] : $types as $type) {
            $limits[$type] = max($limits[$type] ?? 0.0, $until);
        }
        $left = max($limits) - Time::now();
        $this->write('limits', $limits, (int) ceil(max(1.0, $left)));
    }

    /**
     * @param  bool  $ownOnly  Reads only what this process saw.
     */
    public function isBlocked(string $type, bool $ownOnly = false): bool
    {
        $limits = self::validLimits($ownOnly ? [] : $this->read('limits'), $this->memory->get($this->prefix . 'limits'));
        $now = Time::now();

        return ($limits['*'] ?? 0.0) > $now || ($limits[$type] ?? 0.0) > $now;
    }

    public function countDropped(string $type, int $count = 1): void
    {
        $this->dropped[$type] = ($this->dropped[$type] ?? 0) + $count;
    }

    /**
     * The items that this process dropped because of a pause, a refusal, a
     * rate limit or a full buffer, by type.
     *
     * @return array<string, int>
     */
    public function dropped(): array
    {
        return $this->dropped;
    }

    /**
     * Reads a Mothtrap-Rate-Limits header and blocks the types in it. An
     * entry with no time of more than 0 seconds has no effect.
     */
    public function applyRateLimitHeader(?string $header): bool
    {
        if ($header === null || trim($header) === '') {
            return false;
        }
        $applied = false;
        foreach (explode(',', $header) as $entry) {
            $parts = explode(':', trim($entry));
            if (count($parts) < 3 || ! is_numeric($parts[0]) || (float) $parts[0] <= 0.0) {
                continue;
            }
            $types = array_values(array_filter(explode(';', $parts[1]), static fn(string $type): bool => $type !== ''));
            $this->block($types, (float) $parts[0]);
            $applied = true;
        }

        return $applied;
    }

    /**
     * The end of the pause as a Unix time. A time in the past means that the
     * pause is over and that a probe is necessary. 0 means no outage.
     */
    private function pauseEnd(bool $fresh = false): float
    {
        $end = self::endOf($this->memory->get($this->prefix . 'outage'));
        if ($end > Time::now()) {
            return $end;
        }
        $value = $this->read('outage', $fresh);
        if ($value === false) {
            // Another process sent the probe, and the server answered.
            $this->memory->forget($this->prefix . 'outage');

            return 0.0;
        }

        return max($end, self::endOf($value));
    }

    private static function endOf(mixed $value): float
    {
        if (! is_array($value) || ! is_numeric($value['until'] ?? null) || ! is_numeric($value['seconds'] ?? null)) {
            return 0.0;
        }
        $end = (float) $value['until'];

        // If the system clock went back, the end is too far away. Then the
        // pause is over.
        return $end - Time::now() > (float) $value['seconds'] + 1.0 ? 1.0 : $end;
    }

    /**
     * Joins the limits of the store and of the memory. The later end wins.
     *
     * @return array<string, float>
     */
    private static function validLimits(mixed ...$values): array
    {
        $latest = Time::now() + self::MAX_WAIT_SECONDS + 1;
        $limits = [];
        foreach ($values as $value) {
            foreach (is_array($value) ? $value : [] as $type => $until) {
                if (is_numeric($until) && (float) $until <= $latest) {
                    $limits[(string) $type] = max($limits[(string) $type] ?? 0.0, (float) $until);
                }
            }
        }

        return $limits;
    }

    /**
     * Reads a key of the shared store, at most one time in READ_SECONDS. So
     * a loop of events does not make one read of the store for each event.
     */
    private function read(string $name, bool $fresh = false): mixed
    {
        $now = Time::ticks();
        if (! $fresh && isset($this->reads[$name]) && $now - $this->reads[$name][1] < self::READ_SECONDS) {
            return $this->reads[$name][0];
        }
        $value = $this->useStore(fn(): mixed => $this->store->get($this->prefix . $name));
        $this->reads[$name] = [$value, $now];

        return $value;
    }

    private function write(string $name, mixed $value, int $ttl): void
    {
        $this->memory->set($this->prefix . $name, $value, $ttl);
        $this->reads[$name] = [$value, Time::ticks()];
        $this->useStore(function () use ($name, $value, $ttl): void {
            $this->store->set($this->prefix . $name, $value, $ttl);
        });
    }

    /**
     * True for the one process that can do the action of this key.
     */
    private function claim(string $name, int $seconds): bool
    {
        $key = $this->prefix . $name;
        $claimed = $this->useStore(function () use ($key, $seconds): bool {
            if ($this->store instanceof AtomicStateStoreInterface) {
                if ($this->store->add($key, 1, $seconds)) {
                    return true;
                }

                // A store that keeps nothing, for example the null driver of
                // a cache, always says false. Such a store has no pause, too.
                // Then each process acts for itself.
                return $this->store->get($key) === null
                    && $this->store->get($this->prefix . 'outage') === null
                    && $this->memory->add($key, 1, $seconds);
            }
            if ($this->store->get($key) !== null) {
                return false;
            }
            $this->store->set($key, 1, $seconds);

            return true;
        });

        return is_bool($claimed) ? $claimed : $this->memory->add($key, 1, $seconds);
    }

    /**
     * Calls the store. If the store throws or is slow, the process uses only
     * its memory for STORE_REST_SECONDS. So a store with a fault costs one
     * call, not one call for each event. Returns null after a fault.
     *
     * @param  Closure(): mixed  $call
     */
    private function useStore(Closure $call): mixed
    {
        $started = Time::ticks();
        if ($started < $this->storeRestsUntil) {
            return null;
        }
        $value = null;
        $fault = false;
        try {
            $value = $call();
        } catch (\Throwable) {
            $fault = true;
        }
        $ended = Time::ticks();
        if ($fault || $ended - $started > self::SLOW_STORE_SECONDS) {
            $this->storeRestsUntil = $ended + self::STORE_REST_SECONDS;
        }

        return $value;
    }
}
