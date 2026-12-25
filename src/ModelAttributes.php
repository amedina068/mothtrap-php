<?php

declare(strict_types=1);

namespace Mothtrap;

use ReflectionClass;
use ReflectionNamedType;

/**
 * Reads the attributes of an Eloquent model from its memory. It runs no code
 * of the model. If the app changes or hides a value with its own code, the
 * value becomes a marker, because the value of the database can be private.
 *
 * @internal Serializer uses it.
 */
final class ModelAttributes
{
    public const ACCESSOR = '[Accessor]';

    public const CAST = '[Cast]';

    public const ENCRYPTED = '[Encrypted]';

    /** The casts of Eloquent that are not a class, with no argument. */
    private const PLAIN_CASTS = [
        'array', 'bool', 'boolean', 'collection', 'custom_datetime', 'date', 'datetime', 'decimal', 'double',
        'float', 'hashed', 'immutable_custom_datetime', 'immutable_date', 'immutable_datetime', 'int', 'integer',
        'json', 'object', 'real', 'string', 'timestamp',
    ];

    /** The largest number of names, and of casts, that the caches keep. */
    private const MAX_CACHED = 1000;

    /**
     * The attributes with an accessor, for each class. The names are as in
     * normalName().
     *
     * @var array<class-string, array<string, true>>
     */
    private static array $accessors = [];

    /** @var array<array-key, string> */
    private static array $normalNames = [];

    /**
     * The markers of the casts. It does not have the casts with the marker
     * [Cast], because the class can be an enum that is not loaded yet.
     *
     * @var array<string, string|null>
     */
    private static array $castMarkers = [];

    /**
     * The attributes, with the rules of $visible and $hidden. Null when a
     * property of the model is not an array, because the rules are then not
     * known.
     *
     * @return array<array-key, mixed>|null
     */
    public static function read(object $model): ?array
    {
        $properties = get_mangled_object_vars($model);
        $attributes = self::property($properties, 'attributes');
        $visible = self::property($properties, 'visible');
        $hidden = self::property($properties, 'hidden');
        // The model merged the result of casts() into this property.
        $casts = self::property($properties, 'casts');
        if (! is_array($attributes) || ! is_array($visible) || ! is_array($hidden) || ! is_array($casts)) {
            return null;
        }
        if ($visible !== []) {
            $attributes = array_intersect_key($attributes, self::names($visible));
        }
        $attributes = array_diff_key($attributes, self::names($hidden));

        $accessors = self::$accessors[$model::class] ??= self::accessors($model);
        if (count(self::$normalNames) > self::MAX_CACHED) {
            self::$normalNames = [];
        }
        foreach ($attributes as $name => $value) {
            $marker = match (true) {
                $accessors !== [] && isset($accessors[self::$normalNames[$name] ??= self::normalName((string) $name)]) => self::ACCESSOR,
                isset($casts[$name]) => self::castMarker($casts[$name]),
                default => null,
            };
            if ($marker !== null) {
                $attributes[$name] = $marker;
            }
        }

        return $attributes;
    }

    /**
     * The primary key of a model, as the database has it. Null when the query
     * did not load it, or when the model has no single key.
     */
    public static function key(object $model): int|string|null
    {
        $properties = get_mangled_object_vars($model);
        $attributes = self::property($properties, 'attributes');
        $name = self::property($properties, 'primaryKey');
        $key = is_array($attributes) && is_string($name) ? $attributes[$name] ?? null : null;

        return is_int($key) || is_string($key) ? $key : null;
    }

    /**
     * The value of a protected property. A subclass can make it public.
     *
     * @param  array<array-key, mixed>  $properties  The names are as in get_mangled_object_vars().
     */
    public static function property(array $properties, string $name): mixed
    {
        return $properties["\0*\0" . $name] ?? $properties[$name] ?? null;
    }

    /**
     * True for a class of a library. An anonymous class of the app has the
     * name of its parent, then a NUL byte.
     */
    public static function isFrom(string $class, string $namespace): bool
    {
        return str_starts_with($class, $namespace) && ! str_contains($class, "\0");
    }

    /**
     * @param  array<mixed>  $names
     * @return array<array-key, int|string>
     */
    private static function names(array $names): array
    {
        return array_flip(array_filter($names, static fn(mixed $name): bool => is_string($name) || is_int($name)));
    }

    /**
     * Finds getNameAttribute(), and name() with the return type Attribute. The
     * second form can have only a set function, but only a run of the method
     * can tell.
     *
     * @return array<string, true>
     */
    private static function accessors(object $model): array
    {
        $accessors = [];
        foreach ((new ReflectionClass($model))->getMethods() as $method) {
            if (self::isFrom($method->getDeclaringClass()->getName(), 'Illuminate\\')) {
                continue;
            }
            $type = $method->getReturnType();
            if ($type instanceof ReflectionNamedType && $type->getName() === 'Illuminate\Database\Eloquent\Casts\Attribute') {
                $accessors[self::normalName($method->getName())] = true;
            }
            if (preg_match('/^get(.+)Attribute$/is', $method->getName(), $match) === 1) {
                $accessors[self::normalName($match[1])] = true;
            }
        }

        return $accessors;
    }

    /**
     * Eloquent finds the accessor of "first_name" and of "firstName" with the
     * same method name, and PHP ignores the case of a method name.
     */
    private static function normalName(string $name): string
    {
        $name = str_replace(['_', '-', ' '], '', $name);

        return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
    }

    private static function castMarker(mixed $cast): ?string
    {
        if (! is_string($cast)) {
            return self::CAST;
        }
        if (array_key_exists($cast, self::$castMarkers)) {
            return self::$castMarkers[$cast];
        }
        $marker = self::findCastMarker($cast);
        if ($marker !== self::CAST) {
            if (count(self::$castMarkers) >= self::MAX_CACHED) {
                self::$castMarkers = [];
            }
            self::$castMarkers[$cast] = $marker;
        }

        return $marker;
    }

    /**
     * A cast is a type or a class, then ":" and its arguments. An unknown cast
     * is a cast of the app.
     */
    private static function findCastMarker(string $cast): ?string
    {
        [$type, $arguments] = explode(':', $cast, 2) + [1 => ''];
        $plain = strtolower(trim($type));
        $class = ltrim(trim($type), '\\');
        if ($plain === 'encrypted' || str_starts_with($class, 'Illuminate\Database\Eloquent\Casts\AsEncrypted')) {
            return self::ENCRYPTED;
        }
        if (in_array($plain, self::PLAIN_CASTS, true) || self::isEnum($class)) {
            return null;
        }
        if (! self::isFrom($class, 'Illuminate\\')) {
            return self::CAST;
        }
        // For example, AsCollection can have a collection class of the app.
        foreach (explode(',', $arguments) as $argument) {
            $argument = ltrim(trim($argument), '\\');
            if ($argument !== '' && ! self::isFrom($argument, 'Illuminate\\') && ! self::isEnum($argument)) {
                return self::CAST;
            }
        }

        return null;
    }

    /**
     * True for an enum that the app loaded. The SDK loads no file of the app,
     * because an error in the file can stop the process. An enum with the
     * interface Castable has its own cast.
     */
    private static function isEnum(string $class): bool
    {
        return enum_exists($class, false) && ! is_subclass_of($class, 'Illuminate\Contracts\Database\Eloquent\Castable');
    }
}
