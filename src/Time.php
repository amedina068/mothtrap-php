<?php

declare(strict_types=1);

namespace Mothtrap;

use Closure;

final class Time
{
    /** @var (Closure(): float)|null */
    private static ?Closure $clock = null;

    /**
     * The Unix time in seconds.
     */
    public static function now(): float
    {
        return self::$clock !== null ? (self::$clock)() : microtime(true);
    }

    /**
     * Seconds of a clock that only goes forward. Use it for the length of an
     * action, because the system clock can change during the action.
     */
    public static function ticks(): float
    {
        return self::$clock !== null ? (self::$clock)() : hrtime(true) / 1e9;
    }

    /**
     * Replaces the two clocks. Only the tests use it. Give null to go back.
     *
     * @internal
     *
     * @param  (Closure(): float)|null  $clock
     */
    public static function useClock(?Closure $clock): void
    {
        self::$clock = $clock;
    }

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
