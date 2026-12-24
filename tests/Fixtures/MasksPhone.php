<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Fixtures;

use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * A trait of an app with the two forms of an accessor.
 */
trait MasksPhone
{
    public function getHomePhoneAttribute(): string
    {
        AppObject::$calls[] = __FUNCTION__;

        return '***';
    }

    protected function workPhone(): Attribute
    {
        AppObject::$calls[] = __FUNCTION__;

        return Attribute::get(static fn(): string => '***');
    }
}
