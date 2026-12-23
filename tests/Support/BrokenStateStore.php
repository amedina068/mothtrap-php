<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Support;

use Mothtrap\Transport\AtomicStateStoreInterface;
use RuntimeException;

/**
 * A cache server that is down. It counts the calls.
 */
final class BrokenStateStore implements AtomicStateStoreInterface
{
    public int $calls = 0;

    public function get(string $key): mixed
    {
        $this->calls++;
        throw new RuntimeException('cache down');
    }

    public function set(string $key, mixed $value, int $ttlSeconds): void
    {
        $this->calls++;
        throw new RuntimeException('cache down');
    }

    public function add(string $key, mixed $value, int $ttlSeconds): bool
    {
        $this->calls++;
        throw new RuntimeException('cache down');
    }
}
