<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

/**
 * What the key rules tell about a key.
 *
 * @internal
 */
enum Secret
{
    /** The value stays. The text rules still apply to it. */
    case No;

    /** Only a word such as "code" matches. In a text, "code: 5" is prose. */
    case Common;

    /** The word "code" or "key" in the data that the app writes. Only a random text is a secret. */
    case Random;

    /** The value tells if it is a secret. Facts reads it. */
    case Unclear;

    /** The value becomes [Filtered], but the rules look at each field of an object. */
    case NotObject;

    case Yes;
}
