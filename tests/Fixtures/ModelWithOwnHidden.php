<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Fixtures;

final class ModelWithOwnHidden extends Model
{
    public function getHidden(): array
    {
        self::$calls[] = __FUNCTION__;

        return ['notes'];
    }
}
