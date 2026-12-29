<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

/**
 * The checks of the ctype extension, which a PHP installation can omit.
 *
 * An empty text gives false.
 *
 * @internal
 */
final class Ascii
{
    public const DIGITS = '0123456789';

    private const LETTERS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

    public static function isDigits(string $text): bool
    {
        return $text !== '' && strspn($text, self::DIGITS) === strlen($text);
    }

    public static function isLetters(string $text): bool
    {
        return $text !== '' && strspn($text, self::LETTERS) === strlen($text);
    }

    public static function isAlnum(string $text): bool
    {
        return $text !== '' && strspn($text, self::DIGITS . self::LETTERS) === strlen($text);
    }

    public static function isHex(string $text): bool
    {
        return $text !== '' && strspn($text, self::DIGITS . 'abcdefABCDEF') === strlen($text);
    }
}
