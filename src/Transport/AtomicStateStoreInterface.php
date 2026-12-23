<?php

declare(strict_types=1);

namespace Mothtrap\Transport;

/**
 * A state store that can set a value for one process only. After an outage
 * pause, the SDK uses it so that only one process sends the probe. With a
 * store that has no add(), two processes can send a probe at the same time.
 */
interface AtomicStateStoreInterface extends StateStoreInterface
{
    /**
     * Sets the value when the key has no value. Returns true for the one
     * process that set it.
     */
    public function add(string $key, mixed $value, int $ttlSeconds): bool;
}
