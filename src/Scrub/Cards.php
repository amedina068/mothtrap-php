<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

use Mothtrap\Scrubber;

/**
 * The rule for card numbers: the first digits and the length of a card brand,
 * and a correct check digit. One space or one hyphen can be between two digits.
 * A card number starts and ends at the border of a group of digits, so a long
 * number stays. The digits of a UUID also stay.
 *
 * @internal
 */
final class Cards
{
    private const LONGEST = 19;

    /** The number of digits of an IMEI, the number of a phone. */
    public const PHONE_DIGITS = 15;

    /**
     * The shortest group of digits in a card number that is only a part of a
     * run. So "10 20 30" is not a part of a card number.
     */
    private const SHORTEST_GROUP = 3;

    /**
     * The first 4 digits of the card brands: the first and the last number of a
     * range, and the lengths.
     */
    private const BRANDS = [
        // Visa.
        [4000, 4999, [13, 16, 18, 19]],
        // Mastercard.
        [5100, 5599, [16]],
        [2221, 2720, [16]],
        // American Express.
        [3400, 3499, [15]],
        [3700, 3799, [15]],
        // Diners Club.
        [3000, 3059, [14, 16, 17, 18, 19]],
        [3095, 3095, [14, 16, 17, 18, 19]],
        [3600, 3699, [14, 16, 17, 18, 19]],
        [3800, 3999, [14, 16, 17, 18, 19]],
        // JCB.
        [3528, 3589, [16, 17, 18, 19]],
        // Maestro, Elo, Verve, Carnet and RuPay.
        [5000, 5099, [13, 14, 15, 16, 17, 18, 19]],
        [5600, 5899, [13, 14, 15, 16, 17, 18, 19]],
        // Discover, UnionPay, Maestro, Hipercard, Carnet, RuPay and Troy.
        [6000, 6999, [13, 14, 15, 16, 17, 18, 19]],
        // Mir, Carnet, RuPay and UnionPay.
        [2200, 2205, [16, 17, 18, 19]],
        [2869, 2869, [16]],
        [8100, 8199, [16, 17, 18, 19]],
        [8200, 8299, [16]],
        // T-Union.
        [3100, 3199, [19]],
        // Uzcard, Belkart, mada, Napas, Troy, Humo and DinaCard.
        [8600, 8600, [16]],
        [9112, 9112, [16]],
        [9682, 9682, [16]],
        [9704, 9704, [16, 19]],
        [9792, 9792, [16]],
        [9860, 9860, [16]],
        [9891, 9891, [16]],
        // BC and Elcart.
        [9400, 9499, [16]],
    ];

    private const LONG_NUMBER = '~[0-9](?:[ \-]?[0-9]){12}~';

    /** A search for a card number starts at each group of digits. The cost is in characters. */
    private const COST = 12;

    /** The digits of the double of each digit, together. */
    private const DOUBLED = [0, 2, 4, 6, 8, 1, 3, 5, 7, 9];

    /** A UUID in group 1, or a group of digits. */
    private const GROUP = '~((?<![0-9a-z])[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}(?![0-9a-z]))|[0-9]++~i';

    /** A UUID in group 1, or 13 to 19 digits. */
    private const NUMBER = '~((?<![0-9a-z])[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}(?![0-9a-z]))|[0-9](?:[ \-]?[0-9]){12,18}~i';

    /**
     * @param  bool  $isPhone  The key of the text is "imei". Then a number of 15 digits stays.
     * @param  bool  $ofUser  The text is in the data of the user. Then a phone number with "+" stays.
     */
    public static function filter(string $text, bool $isPhone = false, bool $ofUser = false): string
    {
        // Most texts have no 13 digits in a row, so this check comes first.
        $found = preg_match(self::LONG_NUMBER, $text);
        if ($found !== 1) {
            // PCRE can stop at one of its limits.
            return $found === 0 ? $text : Scrubber::NOT_SCRUBBED;
        }
        $edits = new Edits($text);
        $index = 0;
        // True when no digit is before the group, or only one that is not a part of its run.
        $startsRun = true;
        while (($found = preg_match(self::GROUP, $text, $match, PREG_OFFSET_CAPTURE, $index)) === 1) {
            [$group, $index] = $match[0];
            if (isset($match[1])) {
                $index += 36;

                continue;
            }
            $end = $ofUser && self::isPhonePlus($text, $index) ? self::phoneEnd($text, $index) : null;
            if ($end === null) {
                $end = self::cardEnd($text, $index, $startsRun, $isPhone);
                if ($end !== null) {
                    $edits->replace($index, $end, Scrubber::FILTERED);
                }
            }
            if ($end !== null) {
                $index = $end;
                $startsRun = true;
            } else {
                $index += strlen($group);
                $startsRun = self::nextDigit($text, $index, false) === null;
            }
        }
        if ($found === false) {
            return Scrubber::NOT_SCRUBBED;
        }

        return $edits->finish();
    }

    /**
     * Filters each number with 13 to 19 digits and a correct check digit, also
     * when no brand has its first digits. The server lets such a number stay, but
     * version 0.9.0 of the SDK filtered it. No card number starts with 0, 1 or 20. A
     * time in milliseconds starts with 1, and a date such as 20261224 with 20.
     */
    public static function filterAll(string $text): string
    {
        $text = self::filter($text);

        return preg_replace_callback(self::NUMBER, static function (array $match): string {
            $digits = str_replace([' ', '-'], '', $match[0]);

            return isset($match[1]) || $digits[0] < '2' || str_starts_with($digits, '20') || ! self::luhn($digits) ? $match[0] : Scrubber::FILTERED;
        }, $text) ?? Scrubber::NOT_SCRUBBED;
    }

    /** The cost of the rule for the budget of an event. */
    public static function cost(string $text): int
    {
        return preg_match(self::LONG_NUMBER, $text) === 1 ? self::COST * (int) preg_match_all('~[0-9]++~', $text) : 0;
    }

    /**
     * True when the digit is after the "+" of a phone number. A "+" after a
     * letter, a digit or another "+" is a space of a query.
     */
    private static function isPhonePlus(string $text, int $index): bool
    {
        if ($index === 0 || $text[$index - 1] !== '+') {
            return false;
        }
        $before = $index > 1 ? $text[$index - 2] : '';

        return ! (Ascii::isAlnum($before) || $before === '+' || $before > "\x7F");
    }

    /**
     * The end of a phone number of 15 digits at most. Null when the number is
     * longer, or when a later group starts a card number.
     */
    private static function phoneEnd(string $text, int $start): ?int
    {
        $end = $start;
        for ($count = 0; $count <= self::PHONE_DIGITS; $count++) {
            $at = self::nextDigit($text, $end, $count === 0);
            if ($at === null) {
                return $end;
            }
            if ($count > 0 && $at > $end && self::cardEnd($text, $at, false, false) !== null) {
                return null;
            }
            $end = $at + 1;
        }

        return null;
    }

    /**
     * The end of the longest card number that starts at the index. The search
     * reads the groups of digits up to 19 digits.
     */
    private static function cardEnd(string $text, int $start, bool $startsRun, bool $isPhone): ?int
    {
        $number = '';
        $end = $start;
        $hasShortGroup = false;
        $card = null;
        $lengths = null;
        while (true) {
            $size = strspn($text, Ascii::DIGITS, $end, self::LONGEST + 1);
            $number .= substr($text, $end, $size);
            $end += $size;
            $count = strlen($number);
            if ($count >= 4) {
                $lengths ??= self::lengths($number);
            }
            if ($lengths === [] || $count > self::LONGEST) {
                break;
            }
            $next = self::nextDigit($text, $end, false);
            if ($lengths !== null && in_array($count, $lengths, true) && ! ($isPhone && $count === self::PHONE_DIGITS)) {
                // The number of a parcel in the United States has 20 or 22 digits,
                // and starts with 94.
                $isUsual = ! $hasShortGroup && $size >= self::SHORTEST_GROUP && ! str_starts_with($number, '94');
                if (($isUsual || ($startsRun && $next === null)) && self::luhn($number)) {
                    $card = $end;
                }
            }
            $hasShortGroup = $hasShortGroup || $size < self::SHORTEST_GROUP;
            if ($next === null || $count === self::LONGEST || ($hasShortGroup && ! $startsRun)) {
                break;
            }
            $end = $next;
        }

        return $card;
    }

    /**
     * @return list<int>
     */
    private static function lengths(string $number): array
    {
        $first = (int) substr($number, 0, 4);
        foreach (self::BRANDS as [$from, $to, $lengths]) {
            if ($first >= $from && $first <= $to) {
                return $lengths;
            }
        }

        return [];
    }

    /** The index of the next digit of a run. The first digit has no separator before it. */
    private static function nextDigit(string $text, int $index, bool $first): ?int
    {
        $byte = $text[$index] ?? '';
        if (Ascii::isDigits($byte)) {
            return $index;
        }

        return ! $first && ($byte === ' ' || $byte === '-') && Ascii::isDigits($text[$index + 1] ?? '') ? $index + 1 : null;
    }

    private static function luhn(string $digits): bool
    {
        $sum = 0;
        $isSecond = false;
        for ($index = strlen($digits) - 1; $index >= 0; $index--) {
            $digit = (int) $digits[$index];
            $sum += $isSecond ? self::DOUBLED[$digit] : $digit;
            $isSecond = ! $isSecond;
        }

        return $sum % 10 === 0;
    }
}
