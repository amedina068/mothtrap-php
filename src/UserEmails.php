<?php

declare(strict_types=1);

namespace Mothtrap;

use Mothtrap\Scrub\Text;

/**
 * Filters the login in a text of the user, for example in the URL
 * https://admin:secret@example.com. A bare email address stays, because the
 * app gave it. All other text that looks like an email address is a login.
 *
 * Each pattern reads a character one time, so a long text needs linear time.
 *
 * @internal
 */
final class UserEmails
{
    /** A part of the text between spaces and URL separators that has an "@". */
    private const PART = '~(?<![^\s/?#\\\\])[^\s/?#\\\\@]*+@[^\s/?#\\\\]*+~';

    /** The same with "%40", also when the complete URL is encoded. */
    private const ENCODED_PART = '~(?<![A-Za-z0-9._%+\-])(?:[A-Za-z0-9._+\-]|%(?!40))++%40[A-Za-z0-9._%+\-]*+~';

    private const ENCODED_DOMAIN = '~%40[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,}(.*)$~D';

    /** The characters that can come before a bare email address. */
    private const BEFORE = " \t\n\r\v\f\"'`<>([{,;|*";

    /** The characters that can come after a bare email address. */
    private const AFTER = " \t\n\r\v\f\"'`<>)]},;|*!";

    /**
     * Null when PCRE has an error.
     */
    public static function filter(string $text): ?string
    {
        if (str_contains($text, '@')) {
            $source = $text;
            $text = preg_replace_callback(self::PART, static fn(array $match): string => self::part($source, $match[0][0], $match[0][1]), $text, flags: PREG_OFFSET_CAPTURE);
        }
        if ($text !== null && str_contains($text, '%40')) {
            $source = $text;
            $text = preg_replace_callback(self::ENCODED_PART, static fn(array $match): string => self::encodedPart($source, $match[0][0], $match[0][1]), $text, flags: PREG_OFFSET_CAPTURE);
        }

        return $text;
    }

    private static function part(string $text, string $part, int $offset): string
    {
        $last = (int) strrpos($part, '@');
        if (str_ends_with(substr($part, 0, $last), Scrubber::FILTERED)) {
            // The rules for a login already filtered the password, and they keep the name.
            return $part;
        }
        // After "//", also in JSON with "\/\/", the login ends at the last "@".
        if (preg_match('~/\\\\*+/$~D', substr($text, max(0, $offset - 16), min(16, $offset))) === 1) {
            return Scrubber::FILTERED . substr($part, $last);
        }
        $login = self::loginStart($part, $last);
        $end = $login === null ? '' : Scrubber::FILTERED . substr($part, $last);
        $part = $login === null ? $part : substr($part, 0, $login);
        $isMailto = strncasecmp($part, 'mailto:', 7) === 0;
        $part = preg_replace_callback(Text::EMAIL, static function (array $match) use ($text, $offset, $isMailto): string {
            [$email, $start] = $match[0];
            $isBare = self::isBare($text, $offset + $start, $offset + $start + strlen($email), $isMailto && $start === 7);

            return $isBare && ! str_contains($email, '%') ? $email : Scrubber::FILTERED;
        }, $part, flags: PREG_OFFSET_CAPTURE);

        return ($part ?? Scrubber::NOT_SCRUBBED) . $end;
    }

    /**
     * The start of "name:secret" before the last "@", or null. A quote after
     * the colon is the start of a value in JSON.
     */
    private static function loginStart(string $part, int $last): ?int
    {
        $from = strncasecmp($part, 'mailto:', 7) === 0 ? 7 : 0;
        if (preg_match('~:(?!["\'])~', substr($part, 0, $last), $match, PREG_OFFSET_CAPTURE, $from) !== 1) {
            return null;
        }
        $name = substr($part, 0, $match[0][1]);

        return max($from, strlen($name) - strcspn(strrev($name), " \"'`<>()[]{},;=&|"));
    }

    private static function encodedPart(string $text, string $part, int $offset): string
    {
        if (preg_match('~^[^%]*+%40[^%]*+$~D', $part) === 1) {
            $isInUrl = $offset > 0 && in_array($text[$offset - 1], [':', '/'], true);
            $hasDomain = preg_match(self::ENCODED_DOMAIN, $part, $match) === 1;
            $isBare = self::isBare($text, $offset, $offset + strlen($part)) && (! $hasDomain || rtrim($match[1], '.') === '');
            // Text such as "a=b%40c" has no email address and is not a login.
            if ($isBare || (! $hasDomain && ! $isInUrl)) {
                return $part;
            }
        }

        return Scrubber::FILTERED . substr($part, (int) strrpos($part, '%40'));
    }

    /**
     * True when the characters around the email address are not the characters
     * of a URL or of a login.
     */
    private static function isBare(string $text, int $start, int $end, bool $isMailto = false): bool
    {
        $before = $start === 0 ? ' ' : $text[$start - 1];
        if (! $isMailto && ! str_contains(self::BEFORE, $before) && ord($before) < 0x80) {
            return false;
        }
        $after = $text[$end] ?? ' ';
        $next = $text[$end + 1] ?? ' ';

        return match ($after) {
            // The end of a sentence, and not a port or a query.
            ':', '?' => str_contains(" \t\n\r\v\f", $next),
            '\\' => $next !== '/',
            '.' => ! str_contains('/:@%=&?#', $next),
            default => str_contains(self::AFTER, $after) || ord($after) >= 0x80,
        };
    }
}
