<?php

declare(strict_types=1);

namespace Mothtrap;

/**
 * Holds one object of the data. The serializer gives only the class and the
 * key of each Eloquent model in this object. The app gave the full model, so
 * it did not choose the attributes that go out.
 *
 * @internal Only the packages of Mothtrap use it.
 */
final class ModelKeys
{
    private function __construct(public readonly object $value) {}

    /**
     * Puts each object of the data in a ModelKeys. It reads only the part of
     * the data that the serializer reads. Data with no object is not copied.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public static function in(array $data): array
    {
        $nodes = Serializer::MAX_NODES;

        return self::wrap($data, Serializer::MAX_DEPTH, $nodes);
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private static function wrap(array $data, int $depth, int &$nodes): array
    {
        $keys = 0;
        $changed = [];
        foreach ($data as $key => $value) {
            if (++$keys > Serializer::MAX_KEYS || --$nodes < 0) {
                break;
            }
            if (is_object($value) && ! $value instanceof self && ! $value instanceof \Throwable) {
                $changed[$key] = new self($value);
            } elseif (is_array($value) && $depth > 1) {
                $inner = self::wrap($value, $depth - 1, $nodes);
                if ($inner !== $value) {
                    $changed[$key] = $inner;
                }
            }
        }

        return $changed === [] ? $data : array_replace($data, $changed);
    }
}
