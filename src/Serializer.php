<?php

declare(strict_types=1);

namespace Mothtrap;

use BackedEnum;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use JsonSerializable;
use PropertyHookType;
use ReflectionMethod;
use ReflectionProperty;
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
 *
 * The serializer reads the data that an object already has in memory. It runs
 * no code of the object: no method, no iterator, no __get() and no property
 * hook, and it does not start a lazy object. So it cannot run a query, move a
 * cursor or change the app (audit P8). TEXT_TYPES has the only exception: the
 * __toString() of three libraries, which only gives the text of the value.
 */
final class Serializer
{
    public const MAX_DEPTH = 5;

    public const MAX_STRING = 1024;

    public const MAX_KEYS = 100;

    public const MAX_NODES = 2500;

    public const TRUNCATED = '[Truncated]';

    /**
     * The value types that become their text, and the namespace of their
     * library. The class of the object must be in this namespace, so the
     * __toString() of a subclass of the app does not run.
     */
    private const TEXT_TYPES = [
        'Ramsey\Uuid\UuidInterface' => 'Ramsey\Uuid\\',
        'Symfony\Component\Uid\AbstractUid' => 'Symfony\Component\Uid\\',
        'Illuminate\Support\Stringable' => 'Illuminate\Support\\',
    ];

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
            return $this->serializeDate($value);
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
        $text = self::textOf($value);
        if ($text !== null) {
            return self::cut($text, $this->maxString);
        }
        if (isset($this->path[$value])) {
            return '[Recursion]';
        }

        $this->path[$value] = true;
        try {
            return $this->serializeProperties($value, get_mangled_object_vars($value), $depth);
        } finally {
            unset($this->path[$value]);
        }
    }

    /**
     * The text of a value type, for example a UUID. Null for any other object.
     */
    private static function textOf(object $value): ?string
    {
        foreach (self::TEXT_TYPES as $type => $namespace) {
            if ($value instanceof $type && str_starts_with($value::class, $namespace)) {
                try {
                    return (string) $value;
                } catch (Throwable) {
                    return '[' . self::className($value) . ']';
                }
            }
        }

        return null;
    }

    /**
     * A subclass can have its own format(), so a copy of PHP does the work.
     */
    private function serializeDate(DateTimeInterface $value): string
    {
        try {
            return DateTimeImmutable::createFromInterface($value)->format(DateTimeInterface::RFC3339_EXTENDED);
        } catch (Throwable) {
            // The constructor of the subclass did not call its parent.
            return '[' . self::className($value) . ']';
        }
    }

    /**
     * - An Eloquent model gives its attributes, as the database has them.
     * - A JsonSerializable collection or paginator gives its items.
     * - Any other JsonSerializable object gives its class name. Its
     *   jsonSerialize() is code of the app, and its public properties can have
     *   data that jsonSerialize() hides.
     * - Any other object gives its public properties.
     *
     * @param  array<array-key, mixed>  $properties  All the properties, with the names of get_mangled_object_vars().
     */
    private function serializeProperties(object $value, array $properties, int $depth): mixed
    {
        $class = self::className($value);
        if (self::isModel($value)) {
            $attributes = self::modelAttributes($value, $properties);

            return $attributes === null ? '[' . $class . ']' : ['__class' => $class] + $this->serializeArray($attributes, $depth);
        }
        if ($value instanceof JsonSerializable) {
            $items = $value instanceof Traversable ? self::items($properties) : null;

            return match (true) {
                is_array($items) => $this->serializeArray($items, $depth),
                // A paginator has its items in a collection.
                $items instanceof Traversable => $this->serializeObject($items, $depth),
                default => '[' . $class . ']',
            };
        }
        $public = array_filter($properties, static fn(int|string $name): bool => self::isReadable($value, (string) $name), ARRAY_FILTER_USE_KEY);

        return $public === [] ? '[' . $class . ']' : ['__class' => $class] + $this->serializeArray($public, $depth);
    }

    /**
     * True for a public property. A property with a get hook gives another
     * value than the stored one, and the hook is code of the app.
     */
    private static function isReadable(object $value, string $name): bool
    {
        if (str_starts_with($name, "\0")) {
            return false;
        }

        if (PHP_VERSION_ID < 80400) {
            return true;
        }

        return ! (new ReflectionProperty($value, $name))->hasHook(PropertyHookType::Get);
    }

    /**
     * True for an Eloquent model. It is known by its methods, because the core
     * package does not need Laravel.
     */
    public static function isModel(object $value): bool
    {
        return $value instanceof \ArrayAccess
            && method_exists($value, 'getConnectionName')
            && method_exists($value, 'getAttributes')
            && method_exists($value, 'getHidden');
    }

    /**
     * The attributes of a model, with the rules of $visible and $hidden. Null
     * when the app has its own getHidden() or getVisible(). Then only the code
     * of the app knows which attributes are private.
     *
     * @param  array<array-key, mixed>  $properties
     * @return array<array-key, mixed>|null
     */
    private static function modelAttributes(object $model, array $properties): ?array
    {
        foreach (['getHidden', 'getVisible'] as $method) {
            if (method_exists($model, $method) && (new ReflectionMethod($model, $method))->hasPrototype()) {
                return null;
            }
        }
        $attributes = $properties["\0*\0attributes"] ?? null;
        if (! is_array($attributes)) {
            return null;
        }
        $visible = self::names($properties["\0*\0visible"] ?? null);
        if ($visible !== []) {
            $attributes = array_intersect_key($attributes, $visible);
        }

        return array_diff_key($attributes, self::names($properties["\0*\0hidden"] ?? null));
    }

    /**
     * @return array<array-key, int>
     */
    private static function names(mixed $names): array
    {
        return is_array($names) ? array_flip(array_filter($names, 'is_string')) : [];
    }

    /**
     * The value of the property "items", public or not.
     *
     * @param  array<array-key, mixed>  $properties
     */
    private static function items(array $properties): mixed
    {
        foreach ($properties as $name => $value) {
            if ($name === 'items' || str_ends_with((string) $name, "\0items")) {
                return $value;
            }
        }

        return null;
    }
}
