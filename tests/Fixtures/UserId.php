<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Fixtures;

/**
 * An id as a value object of the app.
 */
final class UserId implements \Stringable
{
    public function __construct(private readonly string $value) {}

    public function __toString(): string
    {
        return $this->value === 'broken' ? throw new \RuntimeException('no id') : $this->value;
    }
}
