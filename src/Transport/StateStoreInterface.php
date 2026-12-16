<?php

declare(strict_types=1);

namespace Rustybar\Transport;

/**
 * Keeps the send state (the turn-off state and the rate limits). The default
 * store keeps it in the process. The Laravel package keeps it in the cache,
 * so all PHP workers stop together.
 */
interface StateStoreInterface
{
    public function get(string $key): mixed;

    public function set(string $key, mixed $value, int $ttlSeconds): void;
}
