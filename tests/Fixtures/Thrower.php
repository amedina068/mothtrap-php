<?php

declare(strict_types=1);

namespace Rustybar\Tests\Fixtures;

use RuntimeException;

/**
 * Known functions on known lines for the frame tests. Do not move the lines.
 */
final class Thrower
{
    public const THROW_LINE = 20;

    public const CALL_LINE = 25;

    public function inner(): never
    {
        throw new RuntimeException('thrown by inner');
    }

    public function outer(): never
    {
        $this->inner();
    }

    public static function closure(): \Closure
    {
        return static function (): never {
            throw new RuntimeException('thrown by a closure');
        };
    }
}
