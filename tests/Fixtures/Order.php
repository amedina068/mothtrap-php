<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

/**
 * An Eloquent model with an accessor. In an app, an accessor can run a query.
 */
class Order extends Model
{
    protected $appends = ['parts_count'];

    protected $casts = ['settings' => 'array'];

    /**
     * @param  array<array-key, mixed>  $attributes  As the database gives them.
     */
    public static function of(array $attributes): static
    {
        return (new static())->setRawAttributes($attributes);
    }

    public function getPartsCountAttribute(): int
    {
        AppObject::$calls[] = __FUNCTION__;

        return 1;
    }

    public function getTotalAttribute(mixed $total): mixed
    {
        AppObject::$calls[] = __FUNCTION__;

        return $total;
    }
}
