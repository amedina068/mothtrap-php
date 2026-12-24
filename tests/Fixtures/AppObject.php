<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Fixtures;

use ArrayAccess;
use ArrayIterator;
use Countable;
use IteratorAggregate;
use JsonSerializable;
use Stringable;
use Traversable;

/**
 * An object that records each call of its methods. An app can run a query in
 * all of them.
 *
 * @implements ArrayAccess<string, mixed>
 * @implements IteratorAggregate<int, string>
 */
class AppObject implements ArrayAccess, Countable, IteratorAggregate, JsonSerializable, Stringable
{
    /** @var list<string> */
    public static array $calls = [];

    public string $name = 'public';

    private static function called(string $method): void
    {
        self::$calls[] = $method;
    }

    public function jsonSerialize(): mixed
    {
        self::called(__FUNCTION__);

        return [];
    }

    public function __toString(): string
    {
        self::called(__FUNCTION__);

        return 'text';
    }

    public function count(): int
    {
        self::called(__FUNCTION__);

        return 1000;
    }

    public function getIterator(): Traversable
    {
        self::called(__FUNCTION__);

        return new ArrayIterator([]);
    }

    public function offsetExists(mixed $offset): bool
    {
        self::called(__FUNCTION__);

        return true;
    }

    public function offsetGet(mixed $offset): mixed
    {
        self::called(__FUNCTION__);

        return 1;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        self::called(__FUNCTION__);
    }

    public function offsetUnset(mixed $offset): void
    {
        self::called(__FUNCTION__);
    }

    public function __get(string $name): mixed
    {
        self::called(__FUNCTION__);

        return 1;
    }

    public function __isset(string $name): bool
    {
        self::called(__FUNCTION__);

        return true;
    }

    /**
     * @param  array<mixed>  $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        self::called(__FUNCTION__);

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        self::called(__FUNCTION__);

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        self::called(__FUNCTION__);

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        self::called(__FUNCTION__);

        return [];
    }
}
