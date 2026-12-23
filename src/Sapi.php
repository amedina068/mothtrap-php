<?php

declare(strict_types=1);

namespace Mothtrap;

/**
 * @internal
 */
final class Sapi
{
    /**
     * True for a command and for a queue worker. False in a web server.
     */
    public static function isCli(): bool
    {
        return in_array(PHP_SAPI, ['cli', 'phpdbg', 'embed'], true);
    }
}
