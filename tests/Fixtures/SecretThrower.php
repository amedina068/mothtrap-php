<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Fixtures;

use RuntimeException;

/**
 * Throws next to a line with a secret, for the scrub test of the source
 * lines (audit P15).
 */
final class SecretThrower
{
    public function connect(): never
    {
        $url = 'redis://app:hunter2-in-source@cache.internal:6379';

        throw new RuntimeException('connect failed to ' . $url);
    }
}
