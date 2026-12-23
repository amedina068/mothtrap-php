<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Support;

use Mothtrap\Time;

/**
 * A clock that moves only when the test moves it.
 */
final class TestClock
{
    public float $now = 1797415200.0;

    public static function start(): self
    {
        $clock = new self();
        Time::useClock(static fn(): float => $clock->now);

        return $clock;
    }

    public function forward(float $seconds): void
    {
        $this->now += $seconds;
    }
}
