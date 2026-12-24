<?php

declare(strict_types=1);

namespace Mothtrap\Event;

use Closure;

/**
 * Small functions that change nested parts of an event array. Each function
 * changes a part only when the part is an array.
 */
final class EventArray
{
    /**
     * @param  array<mixed>  $array
     * @param  Closure(array<mixed>): array<mixed>  $change
     * @return array<mixed>
     */
    public static function mapKey(array $array, string $key, Closure $change): array
    {
        if (isset($array[$key]) && is_array($array[$key])) {
            $array[$key] = $change($array[$key]);
        }

        return $array;
    }

    /**
     * Changes each array item of the list at $key.
     *
     * @param  array<mixed>  $array
     * @param  Closure(array<mixed>): array<mixed>  $change
     * @return array<mixed>
     */
    public static function mapEach(array $array, string $key, Closure $change): array
    {
        return self::mapKey($array, $key, static function (array $list) use ($change): array {
            foreach ($list as $index => $item) {
                if (is_array($item)) {
                    $list[$index] = $change($item);
                }
            }

            return $list;
        });
    }

    /**
     * Changes each frame of each exception, and each frame of the stack of a
     * message.
     *
     * @param  array<mixed>  $event
     * @param  Closure(array<mixed>): array<mixed>  $change
     * @return array<mixed>
     */
    public static function mapFrames(array $event, Closure $change): array
    {
        $event = self::mapKey($event, 'stacktrace', static fn(array $stacktrace): array => self::mapEach($stacktrace, 'frames', $change));

        return self::mapEach($event, 'exceptions', static fn(array $exception): array => self::mapEach($exception, 'frames', $change));
    }

    /**
     * Makes the value at $key encode as a JSON object: it removes an empty
     * array and casts a list to an object. PHP encodes both as a JSON array.
     *
     * @param  array<mixed>  $array
     * @return array<mixed>
     */
    public static function objectAt(array $array, string $key): array
    {
        if (! isset($array[$key]) || ! is_array($array[$key])) {
            return $array;
        }
        if ($array[$key] === []) {
            unset($array[$key]);
        } elseif (array_is_list($array[$key])) {
            $array[$key] = (object) $array[$key];
        }

        return $array;
    }

    /**
     * Applies objectAt() to each key of the array.
     *
     * @param  array<mixed>  $array
     * @return array<mixed>
     */
    public static function objectsInside(array $array): array
    {
        foreach (array_keys($array) as $key) {
            $array = self::objectAt($array, (string) $key);
        }

        return $array;
    }
}
