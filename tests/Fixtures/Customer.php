<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Fixtures;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/**
 * A model of an app that hides values with accessors and casts.
 */
class Customer extends Model
{
    use MasksPhone;

    protected $casts = ['iban' => Mask::class];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['passport' => Mask::class . ':4', 'level' => Size::class];
    }

    public function getTaxNumberAttribute(): string
    {
        AppObject::$calls[] = __FUNCTION__;

        return '***';
    }

    protected function birthPlace(): Attribute
    {
        AppObject::$calls[] = __FUNCTION__;

        return Attribute::get(static fn(): string => '***');
    }
}
