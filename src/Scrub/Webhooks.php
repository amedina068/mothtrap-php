<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

use Mothtrap\Scrubber;

/**
 * The secret part of a webhook URL. A person who knows the URL can send
 * messages. For most services the path is the secret, and the host stays. For a
 * Teams workflow and for Google Chat, a parameter is the secret.
 *
 * @internal
 */
final class Webhooks
{
    private const HINT = '~hook|telegram\.org|/services\\\\*/T[A-Z0-9]~i';

    /** One or more slashes. In JSON text, a "/" can have backslashes before it. In a query, it can be %2F. */
    private const SLASH = '(?:\\\\*+/|%2F)++';

    private const HOST = '(?:\b|%2F)';

    private const PORT = '(?::[0-9]+)?+';

    /** The part of the URL that stays. The secret comes after it. */
    private const START = '~(?:'
        . self::HOST . 'hooks\.slack\.com' . self::PORT . self::SLASH . '(?:services|workflows|triggers)' . self::SLASH . '\K'
        // The path of Slack with no host.
        . '|/services' . self::SLASH . '\K(?=T[A-Z0-9]{7,}+' . self::SLASH . 'B[A-Z0-9]{7,}+' . self::SLASH . '[A-Z0-9]{16})'
        . '|' . self::HOST . 'discord(?:app)?\.com' . self::PORT . self::SLASH . 'api' . self::SLASH . '(?:v[0-9]+' . self::SLASH . ')?webhooks' . self::SLASH . '\K'
        // The path of Discord with no host.
        . '|/api' . self::SLASH . '(?:v[0-9]+' . self::SLASH . ')?webhooks' . self::SLASH . '\K(?=[0-9]{15,20}+' . self::SLASH . '[A-Z0-9_\-]{30})'
        . '|' . self::HOST . 'hook\.(?:[a-z0-9\-]+\.){0,5}(?:make|integromat)\.com' . self::PORT . self::SLASH . '\K'
        . '|' . self::HOST . 'hooks\.zapier\.com' . self::PORT . self::SLASH . 'hooks' . self::SLASH . '\K'
        . '|' . self::HOST . 'api\.telegram\.org' . self::PORT . self::SLASH . '(?:file' . self::SLASH . ')?bot\K(*MARK:telegram)'
        . '|\.webhook\.office\.com' . self::PORT . self::SLASH . '\K'
        . '|' . self::HOST . 'outlook\.office(?:365)?\.com' . self::PORT . self::SLASH . 'webhook' . self::SLASH . '\K'
        . ')~i';

    /** The rest of the secret path. A backslash is a part of it only before a "/". */
    private const PATH = '~\G(?:[^\\\\"\'`<>?\#&,;()\[\]{}|\s\x00-\x1F\x7F]++|\\\\++(?=/))*+~';

    /** The token of a Telegram bot. The method after it stays. */
    private const TOKEN = '~\G(?:[^\\\\"\'`<>?\#&,;()\[\]{}|\s\x00-\x1F\x7F/%]++|%(?!2F))*+~i';

    /** The URL of a webhook with its secret in the query, from its host to its end. */
    private const QUERY = '~(?:\.logic\.azure\.(?:com|us|cn)'
        . '|\.api\.(?:(?:gov|high)\.)?powerplatform\.(?:com|microsoft\.us|partner\.microsoftonline\.cn)'
        . '|\.api\.appsplatform\.us'
        . '|(?:\b|%(?:25)*+2F)chat\.googleapis\.com)\b[^\s"\'`<>]*+~i';

    private const QUERY_HINT = '~\.(?:logic\.azure|appsplatform|googleapis)\.|powerplatform\.~i';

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
        if (preg_match(self::HINT, $text) !== 0) {
            $text = self::paths($text);
        }
        if ($text !== null && preg_match(self::QUERY_HINT, $text) !== 0) {
            $text = preg_replace_callback(
                self::QUERY,
                static fn(array $url): string => preg_replace(self::SECRET, '$1' . Scrubber::FILTERED, $url[0]) ?? Scrubber::NOT_SCRUBBED,
                $text,
            );
        }

        return $text;
    }

    private static function paths(string $text): ?string
    {
        $edits = new Edits($text);
        $index = 0;
        while (($found = preg_match(self::START, $text, $match, PREG_OFFSET_CAPTURE, $index)) === 1) {
            $start = $match[0][1];
            if (preg_match(isset($match['MARK']) ? self::TOKEN : self::PATH, $text, $path, 0, $start) !== 1) {
                return null;
            }
            // A mark at the end is a part of the sentence.
            $end = $start + strlen(rtrim($path[0], '.:!'));
            if ($end > $start) {
                $edits->replace($start, $end, Scrubber::FILTERED);
            }
            $index = $end;
        }

        return $found === false ? null : $edits->finish();
    }
}
