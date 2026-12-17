<?php

declare(strict_types=1);

namespace Rustybar;

use BackedEnum;
use Closure;
use DateTimeInterface;
use JsonSerializable;
use SplObjectStorage;
use Throwable;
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
            if ($value instanceof JsonSerializable) {
                try {
                    return $this->serialize($value->jsonSerialize(), $depth);
                } catch (Throwable) {
                    return '[' . self::className($value) . ']';
                }
            }

            $properties = get_object_vars($value);
            if ($properties === []) {
                return '[' . self::className($value) . ']';
            }

            return ['__class' => self::className($value)] + $this->serializeArray($properties, $depth);
        } finally {
            unset($this->path[$value]);
        }
    }
}
