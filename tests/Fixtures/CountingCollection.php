<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Fixtures;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use JsonSerializable;
use Traversable;

/**
 * A collection like the one of Laravel. It counts the calls of
 * jsonSerialize(), for the serializer tests of audit P8.
 *
 * @implements IteratorAggregate<int, string>
 */
final class CountingCollection implements Countable, IteratorAggregate, JsonSerializable
{
    public int $serialized = 0;

    /**
     * @param  list<string>  $items
     */
    public function __construct(private readonly array $items) {}

    public function count(): int
    {
        return count($this->items);
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->items);
    }

    public function jsonSerialize(): mixed
    {
        $this->serialized++;

        return $this->items;
    }
}
