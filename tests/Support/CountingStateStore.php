<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Support;

use Mothtrap\Transport\AtomicStateStoreInterface;
use Mothtrap\Transport\MemoryStateStore;

/**
 * The store of an app, for example Redis. It keeps the name of each call, and
 * it writes them to a file for a test in another process.
 */
final class CountingStateStore implements AtomicStateStoreInterface
{
    /** @var list<string> */
    public array $calls = [];

    private readonly MemoryStateStore $memory;

    public function __construct(private readonly ?string $file = null)
    {
        $this->memory = new MemoryStateStore();
    }

    public function get(string $key): mixed
    {
        $this->count('get ' . $key);

        return $this->memory->get($key);
    }

    public function set(string $key, mixed $value, int $ttlSeconds): void
    {
        $this->count('set ' . $key);
        $this->memory->set($key, $value, $ttlSeconds);
    }

    public function add(string $key, mixed $value, int $ttlSeconds): bool
    {
        $this->count('add ' . $key);

        return $this->memory->add($key, $value, $ttlSeconds);
    }

    private function count(string $call): void
    {
        $this->calls[] = $call;
        if ($this->file !== null) {
            file_put_contents($this->file, $call . "\n", FILE_APPEND);
        }
    }
}
