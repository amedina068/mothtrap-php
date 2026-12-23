<?php

declare(strict_types=1);

namespace Mothtrap\Transport;

/**
 * Keeps the send state: the outage pause, the turn-off state and the rate
 * limits. The default store of plain PHP is FileStateStore, so all the PHP
 * processes of one user on one server stop together. The Laravel package
 * uses the cache.
 *
 * Implement AtomicStateStoreInterface when the store has an atomic add.
 * The values are JSON-safe: numbers, strings, booleans and arrays.
 *
 * A method can throw. The SDK then uses the memory of the process.
 */
interface StateStoreInterface
{
    public function get(string $key): mixed;

    public function set(string $key, mixed $value, int $ttlSeconds): void;
}
