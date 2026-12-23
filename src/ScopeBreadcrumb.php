<?php

declare(strict_types=1);

namespace Mothtrap;

/**
 * One breadcrumb of a scope. The copies of a scope share this object, so the
 * SDK scrubs a breadcrumb one time, not one time for each event.
 *
 * @internal
 */
final class ScopeBreadcrumb
{
    public bool $scrubbed = false;

    public readonly int $bytes;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(public array $data)
    {
        $this->bytes = strlen((string) json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }
}
