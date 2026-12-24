<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Fixtures;

use Illuminate\Contracts\Database\Eloquent\Castable;

/**
 * An enum with its own cast. Eloquent uses the cast, and not the enum.
 */
enum MaskedSize: string implements Castable
{
    case Large = 'large';

    public static function castUsing(array $arguments): string
    {
        return Mask::class;
    }
}
