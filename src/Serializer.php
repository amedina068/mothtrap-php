<?php

declare(strict_types=1);

namespace Mothtrap;

use BackedEnum;
use Closure;
use Countable;
use DateTimeInterface;
use JsonSerializable;
use SplObjectStorage;
use Throwable;
use Traversable;
use UnitEnum;

/**
 * Turns any PHP value into a JSON-safe value with a budget (PROTOCOL.md,
 * section 9). It stops at depth 5, at 1,024 characters for each string, at
 * 100 keys for each array or object, and at a total number of values. It
 * never walks more of the input than the budget allows, so a very large
 * object graph costs little memory.
 */
final class Serializer
{
    public const MAX_DEPTH = 5;

    public const MAX_STRING = 1024;

    public const MAX_KEYS = 100;

    public const MAX_NODES = 2500;

    public const TRUNCATED = '[Truncated]';

    /**
     * True while the SDK captures a fatal error at shutdown. Then the
     * serializer runs no code of the app (audit P8).
     */
    private static bool $safe = false;

    private int $nodes = 0;

    /** @var SplObjectStorage<object, true> */
    private SplObjectStorage $path;

    public function __construct(
        private readonly int $maxDepth = self::MAX_DEPTH,
        private readonly int $maxString = self::MAX_STRING,
        private readonly int $maxKeys = self::MAX_KEYS,
        private readonly int $maxNodes = self::MAX_NODES,
    ) {
        $this->path = new SplObjectStorage();
    }

    /**
     * Serializes one value with a new budget.
     */
    public static function value(mixed $value, int $maxDepth = self::MAX_DEPTH): mixed
    {
        return (new self($maxDepth))->serialize($value);
    }

    /**
     * Runs the callback in the safe mode: the serializer calls no method of
     * an object of the app, for example jsonSerialize() or count(). It reads
     * only the public properties. The fatal-error path at shutdown uses it.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function safely(callable $callback): mixed
    {
        $previous = self::$safe;
        self::$safe = true;
        try {
            return $callback();
        } finally {
            self::$safe = $previous;
        }
    }

    /**
     * Cuts a string to a number of characters. It keeps valid UTF-8.
     */
    public static function cut(string $text, int $max): string
    {
        if (strlen($text) <= $max) {
            return $text;
        }
        if (function_exists('mb_substr')) {
            if (mb_strlen($text, 'UTF-8') <= $max) {
                return $text;
            }

            return mb_substr($text, 0, $max - 3, 'UTF-8') . '...';
        }

        return substr($text, 0, $max - 3) . '...';
    }

    /**
     * The class name of an object. An anonymous class loses the part after
     * its NUL byte (the path and the memory address).
     */
    public static function className(object $value): string
    {
        $name = $value::class;
        $nul = strpos($name, "\0");

        return $nul === false ? $name : substr($name, 0, $nul);
    }

    public function serialize(mixed $value, int $depth = 1): mixed
    {
        $this->nodes++;
        if ($this->nodes > $this->maxNodes) {
            return self::TRUNCATED;
        }

        if ($value === null || is_bool($value) || is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return match (true) {
                is_nan($value) => 'NAN',
                is_infinite($value) => $value > 0 ? 'INF' : '-INF',
                default => $value,
            };
        }
        if (is_string($value)) {
            return self::cut($value, $this->maxString);
        }
        if (is_resource($value) || gettype($value) === 'resource (closed)') {
            return 'resource(' . get_resource_type($value) . ')';
        }
        if ($depth > $this->maxDepth) {
            return self::TRUNCATED;
        }
        if (is_array($value)) {
            return $this->serializeArray($value, $depth);
        }
        if (is_object($value)) {
            return $this->serializeObject($value, $depth);
        }

        return gettype($value);
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private function serializeArray(array $value, int $depth): array
    {
        $out = [];
        $count = 0;
        $isList = array_is_list($value);
        foreach ($value as $key => $item) {
            if ($count >= $this->maxKeys) {
                $more = count($value) - $count;
                if ($isList) {
                    $out[] = sprintf('[%d more items]', $more);
                } else {
                    $out['...'] = sprintf('[%d more keys]', $more);
                }
                break;
            }
            $out[$isList ? $count : self::cut((string) $key, 200)] = $this->serialize($item, $depth + 1);
            $count++;
        }

        return $out;
    }

    private function serializeObject(object $value, int $depth): mixed
    {
        if ($value instanceof Closure) {
            return 'Closure';
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::RFC3339_EXTENDED);
        }
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if ($value instanceof UnitEnum) {
            return $value->name;
        }
        // The client and the options hold the server key (audit P6).
        if ($value instanceof Client || $value instanceof Options || $value instanceof Transport\TransportInterface) {
            return '[' . self::className($value) . ']';
        }
        if ($value instanceof Throwable) {
            return sprintf('%s: %s', self::className($value), self::cut($value->getMessage(), $this->maxString));
        }
        if (isset($this->path[$value])) {
            return '[Recursion]';
        }

        $this->path[$value] = true;
        try {
            if (! self::$safe) {
                try {
                    $special = $this->serializeAppObject($value, $depth);
                } catch (Throwable) {
                    return '[' . self::className($value) . ']';
                }
                if ($special !== null) {
                    return $special;
                }
            }

            $properties = get_object_vars($value);
            if ($properties === [] || $value instanceof JsonSerializable) {
                return '[' . self::className($value) . ']';
            }

            return ['__class' => self::className($value)] + $this->serializeArray($properties, $depth);
        } finally {
            unset($this->path[$value]);
        }
    }

    /**
     * Serializes an object with methods of the app, with a cost limit
     * (audit P8). Returns null when the object has no special form.
     *
     * - An Eloquent model gives its attributes, with no hidden attribute.
     *   The serializer does not call toArray(), so no accessor and no
     *   relation runs a query.
     * - A Countable object with more than 100 items gives its first 100
     *   items through its iterator. The serializer does not call
     *   jsonSerialize(), so a large collection costs little memory.
     * - Any other JsonSerializable object gives jsonSerialize().
     */
    private function serializeAppObject(object $value, int $depth): mixed
    {
        // An Eloquent model, by its methods. The core package does not need
        // Laravel.
        if ($value instanceof \ArrayAccess && method_exists($value, 'getConnectionName') && method_exists($value, 'getAttributes') && method_exists($value, 'getHidden')) {
            $attributes = $value->getAttributes();
            $hidden = $value->getHidden();
            if (is_array($attributes)) {
                if (is_array($hidden)) {
                    $attributes = array_diff_key($attributes, array_flip(array_filter($hidden, 'is_string')));
                }

                return ['__class' => self::className($value)] + $this->serializeArray($attributes, $depth);
            }
        }
        if ($value instanceof Countable && $value instanceof JsonSerializable && count($value) > $this->maxKeys) {
            if (! $value instanceof Traversable) {
                return sprintf('[%s with %d items]', self::className($value), count($value));
            }
            $items = [];
            foreach ($value as $key => $item) {
                if (count($items) >= $this->maxKeys) {
                    break;
                }
                $items[] = [$key, $item];
            }
            $isList = true;
            foreach ($items as $index => [$key]) {
                if ($key !== $index) {
                    $isList = false;
                    break;
                }
            }
            $array = [];
            foreach ($items as [$key, $item]) {
                $array[$isList ? count($array) : (is_int($key) || is_string($key) ? $key : count($array))] = $item;
            }
            $out = $this->serializeArray($array, $depth);
            $more = count($value) - count($items);
            if ($isList) {
                $out[] = sprintf('[%d more items]', $more);
            } else {
                $out['...'] = sprintf('[%d more keys]', $more);
            }

            return $out;
        }
        if ($value instanceof JsonSerializable) {
            return $this->serialize($value->jsonSerialize(), $depth);
        }

        return null;
    }
}
