<?php

declare(strict_types=1);

namespace Rustybar;

final class Time
{
    /**
     * Formats a Unix time as RFC 3339 in UTC with milliseconds, for example
     * 2026-12-16T10:00:00.118Z.
     */
    public static function format(float $time): string
    {
        $seconds = (int) floor($time);
        $millis = (int) floor(($time - $seconds) * 1000);

        return gmdate('Y-m-d\TH:i:s', $seconds) . sprintf('.%03dZ', min($millis, 999));
    }
}
