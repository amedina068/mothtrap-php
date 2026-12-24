<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Fixtures;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use JsonSerializable;
use Traversable;

/**
 * A collection like the one of Laravel. It counts the calls of its methods,
 * for the serializer tests of audit P8.
 *
 * @implements IteratorAggregate<int, mixed>
 */
final class CountingCollection implements Countable, IteratorAggregate, JsonSerializable
{
    public int $calls = 0;

    /**
     * @param  list<mixed>  $items
     */
    public function __construct(private readonly array $items) {}

    public function count(): int
    {
        $this->calls++;

        return count($this->items);
    }

    public function getIterator(): Traversable
    {
        $this->calls++;

        return new ArrayIterator($this->items);
    }

    public function jsonSerialize(): mixed
    {
        $this->calls++;

        return $this->items;
    }
}
