<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Fixtures;

/**
 * The parts of an Eloquent model that the serializer uses.
 */
class Model extends AppObject
{
    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $hidden
     * @param  list<string>  $visible
     */
    public function __construct(protected array $attributes = [], protected array $hidden = [], protected array $visible = []) {}

    public function getConnectionName(): ?string
    {
        self::$calls[] = __FUNCTION__;

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function getAttributes(): array
    {
        self::$calls[] = __FUNCTION__;

        return $this->attributes;
    }

    /**
     * @return list<string>
     */
    public function getHidden(): array
    {
        self::$calls[] = __FUNCTION__;

        return $this->hidden;
    }

    /**
     * @return list<string>
     */
    public function getVisible(): array
    {
        self::$calls[] = __FUNCTION__;

        return $this->visible;
    }
}
