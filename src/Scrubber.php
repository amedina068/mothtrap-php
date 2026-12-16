<?php

declare(strict_types=1);

namespace Rustybar;

/**
 * Removes secrets before the event leaves the app. The rules are the default
 * PII rules of the rustybar server (docs/event-model.md, "PII rules"), so
 * the SDK and the server agree:
 *
 * - The value of a sensitive key becomes [Filtered]. The key stays.
 * - A card number that passes the Luhn check becomes [Filtered].
 * - A sensitive query parameter in a URL becomes key=[Filtered].
 */
final class Scrubber
{
    public const FILTERED = '[Filtered]';

    public const DEFAULT_WORDS = [
        'password', 'passwd', 'pwd', 'secret', 'token', 'api_key', 'apikey', 'access_key',
        'auth', 'credentials', 'cookie', 'session', 'csrf', 'xsrf', 'private_key',
        'client_secret', 'credit_card', 'card_number', 'cvv', 'ssn',
    ];

    /** @var list<string> */
    private array $words;

    /**
     * @param  list<string>  $extraWords  More words of the app.
     */
    public function __construct(array $extraWords = [])
    {
        $words = self::DEFAULT_WORDS;
        foreach ($extraWords as $word) {
            $words[] = self::normalizeKey($word);
        }
        $this->words = array_values(array_unique($words));
    }

    public static function normalizeKey(string $key): string
    {
        return str_replace(['-', ' '], '_', strtolower($key));
    }

    public function isSensitive(string $key): bool
    {
        $normal = self::normalizeKey($key);
        foreach ($this->words as $word) {
            if (str_contains($normal, $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Scrubs a value at all depths.
     */
    public function scrub(mixed $value): mixed
    {
        if (is_string($value)) {
            return $this->scrubCardNumbers($value);
        }
        if (! is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            if (is_string($key) && $this->isSensitive($key)) {
                $value[$key] = self::FILTERED;

                continue;
            }
            $value[$key] = $this->scrub($item);
        }

        return $value;
    }

    /**
     * Scrubs the query string of a URL. The path stays.
     */
    public function scrubUrl(string $url): string
    {
        $position = strpos($url, '?');
        if ($position === false) {
            return $url;
        }
        $fragment = '';
        $hash = strpos($url, '#', $position);
        if ($hash !== false) {
            $fragment = substr($url, $hash);
            $url = substr($url, 0, $hash);
        }

        return substr($url, 0, $position + 1) . $this->scrubQueryString(substr($url, $position + 1)) . $fragment;
    }

    public function scrubQueryString(string $query): string
    {
        $pairs = $query === '' ? [] : explode('&', $query);
        foreach ($pairs as $index => $pair) {
            $key = urldecode(explode('=', $pair, 2)[0]);
            if ($this->isSensitive($key)) {
                $pairs[$index] = explode('=', $pair, 2)[0] . '=' . self::FILTERED;
            }
        }

        return implode('&', $pairs);
    }

    public function scrubCardNumbers(string $text): string
    {
        if (preg_match('/\d/', $text) !== 1) {
            return $text;
        }

        return (string) preg_replace_callback(
            '/\d(?:[ -]?\d){12,18}/',
            static function (array $match): string {
                $digits = (string) preg_replace('/\D/', '', $match[0]);

                return self::luhn($digits) ? self::FILTERED : $match[0];
            },
            $text,
        );
    }

    private static function luhn(string $digits): bool
    {
        $length = strlen($digits);
        if ($length < 13 || $length > 19) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < $length; $i++) {
            $digit = (int) $digits[$length - 1 - $i];
            if ($i % 2 === 1) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
        }

        return $sum % 10 === 0;
    }
}
