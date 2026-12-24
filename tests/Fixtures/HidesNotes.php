<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Fixtures;

/**
 * A trait of an app that removes private data from the output of a model.
 */
trait HidesNotes
{
    /**
     * @return array<string, mixed>
     */
    public function attributesToArray(): array
    {
        AppObject::$calls[] = __FUNCTION__;

        return array_diff_key(parent::attributesToArray(), ['notes' => 1]);
    }
}
