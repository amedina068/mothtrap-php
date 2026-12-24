<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Fixtures;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;

/**
 * A cast of an app that hides the value.
 *
 * @implements CastsAttributes<string, string>
 */
final class Mask implements CastsAttributes
{
    public function get($model, string $key, mixed $value, array $attributes): string
    {
        AppObject::$calls[] = 'cast';

        return '***';
    }

    public function set($model, string $key, mixed $value, array $attributes): mixed
    {
        return $value;
    }
}
