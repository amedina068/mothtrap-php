<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Fixtures;

/**
 * A paginator like the one of Laravel. It has its items in a collection.
 */
final class Paginator extends AppObject
{
    public function __construct(protected mixed $items) {}
}
