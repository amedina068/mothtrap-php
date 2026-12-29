<?php

declare(strict_types=1);

namespace Mothtrap;

use BackedEnum;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Jsonable;
use JsonSerializable;
use Mothtrap\Scrub\Keys;
use PropertyHookType;
use ReflectionClass;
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

    /** The characters of a key. */
    private const MAX_KEY = 200;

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

    /**
     * The methods of an Eloquent model, of a Laravel collection and of a
     * Laravel paginator that choose what the app shows. If the app has its own
     * version of one of them, only the code of the app knows which data is
     * private.
     */
    private const MODEL_OUTPUT = [
        'getHidden', 'getVisible', 'getAttributes', 'getArrayableAttributes', 'getArrayableItems',
        'getCasts', 'getMutatedAttributes', 'castAttribute', 'mutateAttribute', 'mutateAttributeForArray',
        'addDateAttributesToArray', 'addCastAttributesToArray', 'addMutatedAttributesToArray',
        'attributesToArray', 'toArray', 'toJson', 'jsonSerialize',
    ];

    private const LIST_OUTPUT = ['all', 'toArray', 'toJson', 'jsonSerialize'];

    /**
     * An exception of an HTTP client keeps its request and its answer in the
     * properties with these words, for example "responseBody". "request_id" and
     * "response_status" are not private. The extension xdebug adds
     * xdebug_message, a trace in HTML.
     */
    private const HIDDEN_PROPERTIES = '~(?:^|_)(?:configs?|requests?|responses?|resps?|reqs?|headers?|body|bodies|docs?|contents?|history|histories|args|kwargs)(?:_|$)(?!(?:id|status|status_code|code|method|time|duration|count)$)|^xdebug_message$~';

    /**
     * The result of the reflection of each class, because a collection can
     * have many objects of one class.
     *
     * @var array<class-string, array{private: bool, hooked: array<string, true>}>
     */
    private static array $classes = [];

    private int $nodes = 0;

    /** True inside a ModelKeys. */
    private bool $modelKeys = false;

    /** @var SplObjectStorage<object, true> */
    private SplObjectStorage $path;

    public function __construct(
        private readonly int $maxDepth = self::MAX_DEPTH,
        private readonly int $maxString = self::MAX_STRING,
        private readonly int $maxKeys = self::MAX_KEYS,
        private readonly int $maxNodes = self::MAX_NODES,
        private readonly ?Scrubber $scrubber = null,
    ) {
        $this->path = new SplObjectStorage();
    }

    /**
     * Serializes one value with a new budget.
     */
    public static function value(mixed $value, int $maxDepth = self::MAX_DEPTH, ?Scrubber $scrubber = null): mixed
    {
        return (new self($maxDepth, scrubber: $scrubber))->serialize($value);
    }

    /**
     * Cuts a string to a number of characters. It keeps valid UTF-8.
     *
     * @param  Scrubber|null  $scrubber  Its text rules run before the cut. After a cut in "user:password@host", no rule can find the password.
     */
    public static function cut(string $text, int $max, ?Scrubber $scrubber = null): string
    {
        if (strlen($text) <= $max || (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') <= $max)) {
            return $text;
        }

        $text = $scrubber === null ? $text : $scrubber->scrubStart($text, $max);

        return $text === self::TRUNCATED ? $text : self::start($text, $max - 3) . '...';
    }

    /**
     * The first characters of a text.
     *
     * @internal
     */
    public static function start(string $text, int $length): string
    {
        return function_exists('mb_substr') ? mb_substr($text, 0, $length, 'UTF-8') : substr($text, 0, $length);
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

    /**
     * The class and the message of an exception. Its __toString() also gives
     * the stack trace.
     */
    public static function throwableText(Throwable $error, int $max = self::MAX_STRING, ?Scrubber $scrubber = null): string
    {
        return sprintf('%s: %s', self::className($error), self::cut($error->getMessage(), $max, $scrubber));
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
            return self::cut($value, $this->maxString, $this->scrubber);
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
            if ($isList) {
                $out[] = $this->serialize($item, $depth + 1);
            } else {
                $out[self::cut((string) $key, self::MAX_KEY, $this->scrubber)] = self::ofKey((string) $key, $this->serialize($item, $depth + 1), $this->scrubber);
            }
            $count++;
        }

        return $out;
    }

    /** The value of a key. The key rules read a long key before its cut. */
    private static function ofKey(string $key, mixed $value, ?Scrubber $scrubber): mixed
    {
        return $scrubber === null || strlen($key) <= self::MAX_KEY ? $value : $scrubber->scrubCutKey($key, $value);
    }

    private function serializeObject(object $value, int $depth): mixed
    {
        if ($value instanceof ModelKeys) {
            $before = $this->modelKeys;
            $this->modelKeys = true;
            try {
                return $this->serializeObject($value->value, $depth);
            } finally {
                $this->modelKeys = $before;
            }
        }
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
            return self::throwableText($value, $this->maxString, $this->scrubber);
        }
        $text = self::textOf($value);
        if ($text !== null) {
            return self::cut($text, $this->maxString, $this->scrubber);
        }
        if (isset($this->path[$value])) {
            return '[Recursion]';
        }

        $this->path[$value] = true;
        try {
            return $this->serializeData($value, $depth);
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
            if ($value instanceof $type && ModelAttributes::isFrom($value::class, $namespace)) {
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
     * - An Eloquent model gives its attributes, as the database has them. See
     *   ModelAttributes for the values that become a marker. Inside a
     *   ModelKeys, it gives its class and its key.
     * - A Laravel collection or paginator gives its items.
     * - An object that hides data with its own code gives its class name. See
     *   MODEL_OUTPUT, LIST_OUTPUT and __debugInfo().
     * - Any other object with its own output gives its class name. See
     *   hasOutput(). The output method is code of the app, and the public
     *   properties can have data that this method hides.
     * - Any other object gives its public properties.
     */
    private function serializeData(object $value, int $depth): mixed
    {
        $class = self::className($value);
        if ($this->modelKeys && self::isModel($value)) {
            $key = ModelAttributes::key($value);

            return $key === null ? '[' . $class . ']' : ['__class' => $class, 'id' => $this->serialize($key, $depth + 1)];
        }
        $facts = self::$classes[$value::class] ??= self::inspect($value);
        if ($facts['private']) {
            return '[' . $class . ']';
        }
        if (self::isModel($value)) {
            $attributes = ModelAttributes::read($value);

            return $attributes === null ? '[' . $class . ']' : ['__class' => $class] + $this->serializeArray($attributes, $depth);
        }
        if (self::hasOutput($value)) {
            $items = $value instanceof Traversable ? ModelAttributes::property(get_mangled_object_vars($value), 'items') : null;

            return match (true) {
                is_array($items) => $this->serializeArray($items, $depth),
                // A paginator has its items in a collection.
                $items instanceof Traversable => $this->serializeObject($items, $depth),
                default => '[' . $class . ']',
            };
        }
        $public = $this->serializePublic($value, $facts['hooked'], $depth);

        return $public === [] ? '[' . $class . ']' : ['__class' => $class] + $public;
    }

    /**
     * The first public properties. A property with a get hook gives another
     * value than the stored one, and the hook is code of the app.
     *
     * @param  array<string, true>  $hooked
     * @return array<string, mixed>
     */
    private function serializePublic(object $value, array $hooked, int $depth): array
    {
        // A copy of the properties can cost much memory. A loop on the object
        // makes no copy, but it runs an iterator or a hook, and it starts a
        // lazy object.
        $copy = $value instanceof Traversable || $hooked !== []
            || (PHP_VERSION_ID >= 80400 && (new ReflectionClass($value))->isUninitializedLazyObject($value));
        // PHP can loop on the public properties of each object.
        /** @var iterable<array-key, mixed> $properties */
        $properties = $copy ? get_mangled_object_vars($value) : $value;
        $out = [];
        $count = 0;
        foreach ($properties as $name => $item) {
            if ($copy && (str_starts_with((string) $name, "\0") || isset($hooked[$name]))) {
                continue;
            }
            $count++;
            if ($count <= $this->maxKeys) {
                $out[self::cut((string) $name, self::MAX_KEY, $this->scrubber)] = self::ofKey((string) $name, $this->serialize($item, $depth + 1), $this->scrubber);
            }
        }
        if ($count > $this->maxKeys) {
            $out['...'] = sprintf('[%d more keys]', $count - $this->maxKeys);
        }

        return $out;
    }

    /**
     * The public properties that hold text, a number or a boolean. It runs no
     * code of the object: no method, no getter and no property hook. A class
     * with its own __debugInfo() hides data, so it gives nothing. A name with a
     * word of HIDDEN_PROPERTIES never goes out.
     *
     * @return array<string, bool|float|int|string>
     */
    public static function publicScalars(object $value, ?Scrubber $scrubber = null): array
    {
        $facts = self::inspect($value);
        $out = [];
        foreach ($facts['private'] ? [] : get_mangled_object_vars($value) as $name => $item) {
            if (is_scalar($item) && ! str_starts_with((string) $name, "\0") && ! isset($facts['hooked'][$name])
                && ! self::isHidden((string) $name)) {
                $value = self::ofKey((string) $name, is_string($item) ? self::cut($item, self::MAX_STRING, $scrubber) : $item, $scrubber);
                $out[self::cut((string) $name, self::MAX_KEY, $scrubber)] = is_scalar($value) ? $value : Scrubber::FILTERED;
            }
            if (count($out) >= self::MAX_KEYS) {
                break;
            }
        }

        return $out;
    }

    private static function isHidden(string $name): bool
    {
        return preg_match(self::HIDDEN_PROPERTIES, Keys::split($name)) !== 0
            || preg_match(self::HIDDEN_PROPERTIES, Keys::split($name, false)) !== 0;
    }

    /**
     * True for an object that tells with an interface that it makes its own
     * output. The interfaces of Laravel do not need to exist.
     */
    private static function hasOutput(object $value): bool
    {
        return $value instanceof JsonSerializable || $value instanceof Arrayable || $value instanceof Jsonable;
    }

    /**
     * Tells if the class hides data with its own code, and which public
     * properties have a get hook.
     *
     * @return array{private: bool, hooked: array<string, true>}
     */
    private static function inspect(object $value): array
    {
        $class = new ReflectionClass($value);
        $output = match (true) {
            self::isModel($value) => self::MODEL_OUTPUT,
            $value instanceof Traversable && self::hasOutput($value) => self::LIST_OUTPUT,
            default => [],
        };
        $private = $class->hasMethod('__debugInfo') && $class->getMethod('__debugInfo')->isUserDefined();
        foreach ($output as $method) {
            // The methods of a trait have the class that uses the trait.
            $private = $private || ($class->hasMethod($method)
                && ! ModelAttributes::isFrom($class->getMethod($method)->getDeclaringClass()->getName(), 'Illuminate\\'));
        }
        $hooked = [];
        if (PHP_VERSION_ID >= 80400) {
            foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
                if ($property->hasHook(PropertyHookType::Get)) {
                    $hooked[$property->getName()] = true;
                }
            }
        }

        return ['private' => $private, 'hooked' => $hooked];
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
}
