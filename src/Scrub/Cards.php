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
    private const DIGITS = '0123456789';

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

    private const UUID = '~\G[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}(?![0-9a-z])~i';

    /**
     * @param  bool  $isPhone  The key of the text is "imei". Then a number of 15 digits stays.
     * @param  bool  $ofUser  The text is in the data of the user. Then a phone number with "+" stays.
     */
    public static function filter(string $text, bool $isPhone = false, bool $ofUser = false): string
    {
        // Most texts have no 13 digits in a row, so this check comes first.
        $found = preg_match('~[0-9](?:[ \-]?[0-9]){12}~', $text);
        if ($found !== 1) {
            // PCRE can stop at one of its limits.
            return $found === 0 ? $text : Scrubber::NOT_SCRUBBED;
        }
        $edits = new Edits($text);
        $length = strlen($text);
        $index = 0;
        // True after a letter or a digit. No UUID starts there.
        $inWord = false;
        // True when no digit is before the group, or only one that is not a part of its run.
        $startsRun = true;
        while ($index < $length) {
            $byte = $text[$index];
            if (! $inWord && ($text[$index + 8] ?? '') === '-' && ctype_xdigit($byte) && preg_match(self::UUID, $text, $match, 0, $index) === 1) {
                $index += 36;

                continue;
            }
            if (! ctype_digit($byte)) {
                $inWord = ctype_alnum($byte);
                $index++;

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
                $index += strspn($text, self::DIGITS, $index);
                $startsRun = self::nextDigit($text, $index, false) === null;
            }
            $inWord = true;
        }

        return $edits->finish();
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

        return ! (ctype_alnum($before) || $before === '+' || $before > "\x7F");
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
     * reads at most 20 digits.
     */
    private static function cardEnd(string $text, int $start, bool $startsRun, bool $isPhone): ?int
    {
        $number = '';
        $end = $start;
        $group = 0;
        $hasShortGroup = false;
        $card = null;
        while (($at = self::nextDigit($text, $end, $number === '')) !== null) {
            if ($at > $end) {
                $hasShortGroup = $hasShortGroup || $group < self::SHORTEST_GROUP;
                $group = 0;
            }
            if (strlen($number) === self::LONGEST) {
                break;
            }
            $number .= $text[$at];
            $group++;
            $end = $at + 1;
            $count = strlen($number);
            if ($count === 4 && self::lengths($number) === []) {
                return null;
            }
            if (ctype_digit($text[$end] ?? '') || ($isPhone && $count === self::PHONE_DIGITS)) {
                continue;
            }
            $isRun = $startsRun && self::nextDigit($text, $end, false) === null;
            // The number of a parcel in the United States has 20 or 22 digits,
            // and starts with 94.
            $isUsual = ! $hasShortGroup && $group >= self::SHORTEST_GROUP && ! str_starts_with($number, '94');
            if (($isRun || $isUsual) && in_array($count, self::lengths($number), true) && self::luhn($number)) {
                $card = $end;
            }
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
        if (ctype_digit($byte)) {
            return $index;
        }

        return ! $first && ($byte === ' ' || $byte === '-') && ctype_digit($text[$index + 1] ?? '') ? $index + 1 : null;
    }

    private static function luhn(string $digits): bool
    {
        $sum = 0;
        foreach (str_split(strrev($digits)) as $index => $digit) {
            $digit = (int) $digit * ($index % 2 + 1);
            $sum += $digit > 9 ? $digit - 9 : $digit;
        }

        return $sum % 10 === 0;
    }
}
