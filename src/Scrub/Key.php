<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

/**
 * A key in a text, before the sign that Fields found.
 *
 * @internal
 */
final class Key
{
    /**
     * @param  string|null  $quote  The quote of the key with the backslashes before it.
     * @param  bool  $spaced  White space comes between the key and the sign.
     * @param  string  $before  The byte before a key with no quotes.
     */
    public function __construct(
        public readonly string $name,
        public Secret $secret,
        public readonly ?string $quote = null,
        public readonly bool $spaced = false,
        public readonly string $before = '',
    ) {}
}
