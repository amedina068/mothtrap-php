<?php

declare(strict_types=1);

namespace Rustybar\Transport;

/**
 * Sends nothing. The client uses it when the SDK has no URL or no key.
 */
final class NullTransport implements TransportInterface
{
    public function send(array $items, array $sdk): array
    {
        return [];
    }
}
