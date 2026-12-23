<?php

declare(strict_types=1);

namespace Mothtrap\Transport;

use Mothtrap\Time;

/**
 * Keeps the send state in the process. Use it for a client that must not see
 * the state of the other processes, for example in a test.
 */
final class MemoryStateStore implements AtomicStateStoreInterface
{
    /** @var array<string, array{0: mixed, 1: float}> */
    private array $values = [];

    public function get(string $key): mixed
    {
        if (! isset($this->values[$key])) {
            return null;
        }
        [$value, $until] = $this->values[$key];
        if ($until < Time::now()) {
            unset($this->values[$key]);

            return null;
        }

        return $value;
    }

    public function set(string $key, mixed $value, int $ttlSeconds): void
    {
        $this->values[$key] = [$value, Time::now() + $ttlSeconds];
    }

    public function add(string $key, mixed $value, int $ttlSeconds): bool
    {
        if ($this->get($key) !== null) {
            return false;
        }
        $this->set($key, $value, $ttlSeconds);

        return true;
    }

    public function forget(string $key): void
    {
        unset($this->values[$key]);
    }
}
