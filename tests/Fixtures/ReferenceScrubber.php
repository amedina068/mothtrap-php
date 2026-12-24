<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Fixtures;

use Mothtrap\Scrubber;

/**
 * The text rules of version 0.4.0, with the patterns that can go back. The
 * faster patterns of the scrubber must give the same text.
 */
final class ReferenceScrubber
{
    private const EMAIL_PATTERN = '~[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,}~';

    private const KEY_VALUE_PATTERN = '~(?<![A-Za-z0-9_.\-\[\]])(["\']?)([A-Za-z_][A-Za-z0-9_.\-\[\]]*)\1'
        . '(?:(\s*[=:]\s*)("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')|(=)([^\s&,;\'"()<>{}\[\]]+))~';

    /**
     * The rules of version 0.8.0 for a key with a value: the rules of version
     * 0.4.0, and 'name' => 'value' for the strong words.
     */
    public static function scrubTextAs080(string $text, Scrubber $scrubber): string
    {
        return (string) preg_replace_callback(
            '~(["\'])([A-Za-z_][A-Za-z0-9_.\-]*)\1\s*=>\s*(["\'])((?:(?!\3)[^\\\\]|\\\\.)+)\3~s',
            static fn(array $match): string => preg_match('/password|token|api_key/', $match[2]) === 1
                ? str_replace($match[4], Scrubber::FILTERED, $match[0])
                : $match[0],
            self::scrubText($text, $scrubber),
        );
    }

    public static function scrubText(string $text, Scrubber $scrubber): string
    {
        foreach (Scrubber::VALUE_PATTERNS as $pattern => $replacement) {
            $text = (string) preg_replace($pattern, $replacement, $text);
        }
        $text = (string) preg_replace_callback(
            self::KEY_VALUE_PATTERN,
            static function (array $match) use ($scrubber): string {
                $quote = $match[1];
                $prose = $quote === '' && trim($match[3] ?? '') === ':';
                if ($prose || ! $scrubber->isSensitive($match[2])) {
                    return $match[0];
                }
                if (($match[5] ?? '') === '=') {
                    return $quote . $match[2] . $quote . '=' . Scrubber::FILTERED;
                }
                $valueQuote = substr($match[4] ?? '', 0, 1);

                return $quote . $match[2] . $quote . ($match[3] ?? '') . $valueQuote . Scrubber::FILTERED . $valueQuote;
            },
            $text,
        );
        $text = (string) preg_replace(self::EMAIL_PATTERN, Scrubber::FILTERED, $text);

        return (string) preg_replace_callback(
            // The one difference: no card starts with 0 or 1.
            '/\d(?:[ -]?\d){12,18}/',
            static fn(array $match): string => $match[0][0] > '1' && self::luhn((string) preg_replace('/\D/', '', $match[0])) ? Scrubber::FILTERED : $match[0],
            $text,
        );
    }

    private static function luhn(string $digits): bool
    {
        $sum = 0;
        foreach (str_split(strrev($digits)) as $index => $digit) {
            $number = (int) $digit * ($index % 2 === 1 ? 2 : 1);
            $sum += $number > 9 ? $number - 9 : $number;
        }

        return $sum % 10 === 0;
    }
}
