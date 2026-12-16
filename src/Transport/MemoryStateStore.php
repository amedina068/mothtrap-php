<?php

declare(strict_types=1);

namespace Rustybar\Transport;

final class MemoryStateStore implements StateStoreInterface
{
    /** @var array<string, array{0: mixed, 1: float}> */
    private array $values = [];

    public function get(string $key): mixed
    {
        if (! isset($this->values[$key])) {
            return null;
        }
        [$value, $until] = $this->values[$key];
        if ($until < microtime(true)) {
            unset($this->values[$key]);

            return null;
        }

        return $value;
    }

    public function set(string $key, mixed $value, int $ttlSeconds): void
    {
        $this->values[$key] = [$value, microtime(true) + $ttlSeconds];
    }
}
