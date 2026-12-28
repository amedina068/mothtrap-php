<?php

declare(strict_types=1);

namespace Mothtrap;

/**
 * Filters the secret in the query of a webhook URL: a workflow of Power
 * Automate, which Microsoft Teams uses, and Google Chat. A person who has the
 * secret can send messages. The Mothtrap server has the same rule.
 *
 * @internal
 */
final class WebhookUrls
{
    /** A text that each host needs. A search for it is faster than the pattern. */
    private const NEEDLES = ['chat.googleapis.', '.logic.azure.', 'powerplatform.', '.appsplatform.'];

    /** The URL from its host to its end. */
    private const URL = '~(?:\.logic\.azure\.(?:com|us|cn)'
        . '|\.api\.(?:(?:gov|high)\.)?powerplatform\.(?:com|microsoft\.us|partner\.microsoftonline\.cn)'
        . '|\.api\.appsplatform\.us'
        . '|(?:\b|%(?:25)*+2F)chat\.googleapis\.com)\b[^\s"\'`<>]*+~i';

    /**
     * A secret parameter and its value. In JSON text, "&" and "=" can be \u0026
     * and \u003d. In the query of another URL, a character can be %26 or %2526.
     */
    private const SECRET = '~((?:[?&;]|\\\\u0026|%(?:25)*+(?:26|3F))(?:sig|key|token)(?:=|\\\\u003d|%(?:25)*+3D))'
        . '(?:[A-Z0-9_.\~+/=*\-]++|\\\\u003d|\\\\/|%(?:25)*+(?:2B|2D|2E|2F|3D|5F|7E))++~i';

    /**
     * Null when PCRE stops at one of its limits.
     */
    public static function filter(string $text): ?string
    {
        foreach (self::NEEDLES as $needle) {
            if (stripos($text, $needle) !== false) {
                return preg_replace_callback(
                    self::URL,
                    static fn(array $url): string => preg_replace(self::SECRET, '$1' . Scrubber::FILTERED, $url[0]) ?? Scrubber::NOT_SCRUBBED,
                    $text,
                );
            }
        }

        return $text;
    }
}
