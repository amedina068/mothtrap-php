<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

use Mothtrap\Scrubber;
use Mothtrap\UserEmails;

/**
 * The rules for the known forms of a secret in a text: a token, a private key
 * and the password of a URL. It also has the rule for the parts of a path that
 * look like a token.
 *
 * The text comes from unknown people. So each pattern reads a character a fixed
 * number of times.
 *
 * @internal
 */
final class Text
{
    /** The password of a URL. In JSON text, each "/" can have backslashes before it. */
    private const USER_INFO = '~(?<=[a-z0-9+.\-])(:\\\\*+/\\\\*+/[^\s/:@]*+):[^\s/@]++@~i';

    /** The token of a Telegram bot. */
    private const BOT_TOKEN = '~\b[0-9]{8,12}+:AA[A-Za-z0-9_\-]{33}~';

    /** A JSON Web Token: two base64url parts that start with {" and a signature. */
    private const JWT = '~\beyJ[A-Za-z0-9_\-]++(*SKIP)\.eyJ[A-Za-z0-9_\-]++\.[A-Za-z0-9_\-]*+~';

    /** The tokens with a fixed start. */
    private const TOKEN = '~\b(?:'
        // Mothtrap: mts_ and mtp_, or rbs_ and rbp_ from before the rename.
        . '(?:mt|rb)[sp]_[0-9a-f]{32}\b'
        // AWS.
        . '|(?:AKIA|ASIA)[A-Z0-9]{16}\b'
        // Stripe, and the secret of its webhooks.
        . '|(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{10,}+'
        . '|whsec_[A-Za-z0-9+/=]{16,}+'
        // GitHub and GitLab.
        . '|gh[pousr]_[A-Za-z0-9]{36,}+'
        . '|github_pat_[A-Za-z0-9_]{22,}+'
        . '|glpat-[A-Za-z0-9_\-]{20,}+'
        // Slack.
        . '|xox[abeoprs]-[A-Za-z0-9\-]{10,}+'
        . '|xapp-[0-9]-[A-Za-z0-9\-]{10,}+'
        // OpenAI and Anthropic.
        . '|sk-(?:(?:proj|ant|svcacct|admin)-[A-Za-z0-9_\-]{20,}+|[A-Za-z0-9]{32,}+)'
        // Google.
        . '|AIza[0-9A-Za-z_\-]{35}'
        // A Laravel key of 32 or 16 bytes.
        . '|base64:(?:[A-Za-z0-9+/]{43}=|[A-Za-z0-9+/]{22}==))~';

    /** The text that a match of TOKEN needs. This search is faster. */
    private const TOKEN_HINT = '~[sp]_|AKIA|ASIA|k_live_|k_test_|whsec_|gh[our]_|github_pat_|glpat-|xox|xapp-|sk-|AIza|base64:~';

    /** The hash of a password: bcrypt and Argon2. */
    private const HASH = '~\$2[abxy]?\$[0-9]{2}\$[./A-Za-z0-9]{22,}+|\$argon2(?:id|i|d)\$[A-Za-z0-9=,$./+]++~';

    private const BEARER = '~\b(bearer)\s++([A-Za-z0-9._\~+/=|\-]{8,}+)~i';

    private const BASIC = '~\b(basic\s++)([A-Za-z0-9+/]{2,}+={0,2})~i';

    /** A match starts only at the start of a run of name characters, or at the end of the last match. So a long run needs one read. */
    public const EMAIL = '~(?:\G|(?<![A-Za-z0-9._%+\-]))[A-Za-z0-9._%+\-]++@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,}~';

    private const ENCODED_EMAIL = '~(?<![A-Za-z0-9._%+\-])(?:[A-Za-z0-9._+\-]|%(?!40))++%40[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,}~';

    private const KEY_NAME = '[A-Z0-9 ]{0,40}PRIVATE KEY(?: BLOCK)?-----';

    private const KEY_BEGIN = '~-----BEGIN ' . self::KEY_NAME . '~';

    /** The line after the body of a private key. */
    private const KEY_LINE = '~-----(?:END ' . self::KEY_NAME . '|BEGIN )~';

    private const KEY_HEADER = '(?i:proc-type|dek-info|version|comment|hash|charset|messageid):';

    /**
     * The first characters of the body of a private key with no END line. The lines of an
     * encrypted key and of a PGP key can come before the body, for example
     * "DEK-Info: AES-256-CBC,0A1B". In code and in JSON text, each line can be a string.
     */
    private const KEY_BODY = '~^(?:[\s:;,"\'`+>|*#]|\\\\++[nr])*+(?:'
        . '(?:' . self::KEY_HEADER . '(?s:.*?)(?<![A-Za-z0-9+/=]))?[A-Za-z0-9+/=]{16,}+(?!:)'
        // A size limit can cut the body after some characters.
        . '|(?:' . self::KEY_HEADER . '(?s:.*)(?:[\n\r]|\\\\[nr]))?[A-Za-z0-9+/=]++(?:\.\.\.|…)$'
        . '|(?<=[nr\s])[A-Za-z0-9+/=]{4,}+(?:\\\\++[nr]|[\s"\'])*+$)~D';

    /**
     * Each line can have other text before the key, for example the time of a log. A part
     * of a key is a long word with a capital, a small letter and a digit. A path such as
     * "/etc/ssl/private/server" is not a part of a key.
     */
    private const KEY_WORD = '~(?<![A-Za-z0-9+/=])(?!/)(?=[a-z0-9+/=]*+[A-Z])(?=[A-Z0-9+/=]*+[a-z])(?=[A-Za-z+/=]*+[0-9])[A-Za-z0-9+/=]{16}'
        . '|(?<![A-Za-z0-9+])(?=[a-z0-9+]*+[A-Z])(?=[A-Z0-9+]*+[a-z])(?=[A-Za-z+]*+[0-9])[A-Za-z0-9+]{16}'
        . '|[A-Za-z0-9+]{40}~';

    private const UUID = '~^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$~iD';

    /**
     * Applies all the rules for a text.
     *
     * @param  string  $parent  The key that has the text.
     * @param  bool  $isId  The text is the id of a user. Many ids have 13 to 19 digits, so the card rule does not apply.
     */
    public static function values(string $text, string $parent, Rules $rules, bool $isId = false): string
    {
        $isUrl = strpbrk($text, '/%') !== false;
        $hasColon = str_contains($text, ':');
        $hasAddress = $hasColon && str_contains($text, '@');
        $hasEncodedAddress = str_contains($text, '%40') || str_contains($text, '%2540');
        // PCRE gives null when it stops at one of its limits. The text can then
        // still have a secret.
        $text = $isUrl ? Webhooks::filter($text) : $text;
        if ($text !== null && $hasAddress) {
            $text = Logins::ofUrls($text);
            $text = $text === null ? null : preg_replace(self::USER_INFO, '$1:' . Scrubber::FILTERED . '@', $text);
        }
        if ($text !== null && $hasEncodedAddress) {
            $text = Logins::ofUrls($text, true);
        }
        $text = $text === null ? null : self::tokens($text, $hasColon);
        if ($text === null) {
            return Scrubber::NOT_SCRUBBED;
        }
        if (str_contains($text, 'PRIVATE KEY')) {
            $text = self::privateKeys($text);
        }
        if (strpbrk($text, '=:') !== false) {
            $text = Fields::filter($text, $parent, 0, $rules);
        }
        if (str_contains($text, '</')) {
            $text = Fields::tags($text, $rules);
        }
        if (stripos($text, 'basic') !== false) {
            $text = preg_replace_callback(self::BASIC, self::basic(...), $text) ?? Scrubber::NOT_SCRUBBED;
        }
        if (str_contains($text, '--')) {
            $text = Fields::options($text, $rules);
        }
        if ($hasAddress) {
            $text = Logins::ofHosts($text) ?? Scrubber::NOT_SCRUBBED;
        }
        if ($hasEncodedAddress) {
            $text = Logins::ofHosts($text, true) ?? Scrubber::NOT_SCRUBBED;
        }
        if ($rules->ofUser) {
            // The app gives the address of a user on purpose, so only a login goes.
            $text = UserEmails::filter($text) ?? Scrubber::NOT_SCRUBBED;
        } elseif (! $isId) {
            $text = self::emails($text);
        }

        return match (true) {
            $isId => $text,
            $rules->ofUser => Cards::filter($text, $parent !== '' && Keys::isPhoneId($parent), true),
            default => Cards::filterAll($text),
        };
    }

    private static function tokens(string $text, bool $hasColon): ?string
    {
        if ($hasColon && str_contains($text, ':AA')) {
            $text = preg_replace(self::BOT_TOKEN, Scrubber::FILTERED, $text);
        }
        if ($text !== null && str_contains($text, 'eyJ')) {
            $text = preg_replace(self::JWT, Scrubber::FILTERED, $text);
        }
        if ($text !== null && preg_match(self::TOKEN_HINT, $text) !== 0) {
            $text = preg_replace(self::TOKEN, Scrubber::FILTERED, $text);
        }
        if ($text !== null && stripos($text, 'bearer') !== false) {
            // "Bearer authentication" is not a token.
            $text = preg_replace_callback(
                self::BEARER,
                static fn(array $match): string => strpbrk($match[2], '0123456789._~+/=|-') === false ? $match[0] : $match[1] . ' ' . Scrubber::FILTERED,
                $text,
            );
        }
        if ($text !== null && str_contains($text, '$')) {
            $text = preg_replace(self::HASH, Scrubber::FILTERED, $text);
        }

        return $text;
    }

    /**
     * The text after "Basic" is a secret when it is the base64 form of
     * user:password.
     *
     * @param  array<string>  $match
     */
    private static function basic(array $match): string
    {
        $encoded = rtrim($match[2], '=');
        $user = (string) base64_decode(strlen($encoded) % 4 === 1 ? substr($encoded, 0, -1) : $encoded, true);

        return str_contains($user, ':') && preg_match('~^\P{Cc}+$~uD', $user) === 1 ? $match[1] . Scrubber::FILTERED : $match[0];
    }

    /**
     * Filters the email addresses. In the user, they stay, because the app gives them
     * on purpose. The server filters them only with the setting "Hide email addresses".
     */
    public static function emails(string $text): string
    {
        if (str_contains($text, '@')) {
            $text = preg_replace(self::EMAIL, Scrubber::FILTERED, $text) ?? Scrubber::NOT_SCRUBBED;
        }
        if (str_contains($text, '%40')) {
            $text = preg_replace(self::ENCODED_EMAIL, Scrubber::FILTERED, $text) ?? Scrubber::NOT_SCRUBBED;
        }

        return $text;
    }

    /**
     * Filters each private key in PEM form, also when its end is cut. A text about
     * the start line stays. The body of a key ends at the next BEGIN line, so the
     * loop reads each part one time.
     */
    public static function privateKeys(string $text): string
    {
        $bytes = new Source($text);
        $edits = new Edits($text);
        $length = strlen($text);
        $start = 0;
        while (($found = preg_match(self::KEY_BEGIN, $text, $begin, PREG_OFFSET_CAPTURE, $start)) === 1) {
            $body = $begin[0][1] + strlen($begin[0][0]);
            $hasLine = preg_match(self::KEY_LINE, $text, $line, PREG_OFFSET_CAPTURE, $body) === 1;
            $lineEnd = $hasLine ? $line[0][1] + strlen($line[0][0]) : $length;
            $bytes->count($lineEnd - $start);
            if ($bytes->isOver()) {
                $edits->replace($start, $length, Scrubber::FILTERED);
                break;
            }
            if ($hasLine && str_starts_with($line[0][0], '-----END')) {
                $end = $lineEnd;
            } else {
                $end = $hasLine ? $line[0][1] : $length;
                $key = substr($text, $body, $end - $body);
                // PCRE can stop at one of its limits. Then the text is a key.
                if (preg_match(self::KEY_BODY, $key) === 0 && preg_match(self::KEY_WORD, $key) === 0) {
                    $start = $body;

                    continue;
                }
            }
            $edits->replace($begin[0][1], $end, Scrubber::FILTERED);
            $start = $end;
        }

        return $found === false ? Scrubber::NOT_SCRUBBED : $edits->finish();
    }

    /** The length of the scheme and the host at the start of a URL. */
    public static function hostLength(string $url): int
    {
        return preg_match('~^[a-z][a-z0-9+.\-]*+://[^/]*+~i', $url, $match) === 1 ? strlen($match[0]) : 0;
    }

    /**
     * A part of a path is like a token when it has 32 or more characters of
     * [A-Za-z0-9_-], a digit, and three or fewer "-" and "_", and is not a UUID. A
     * shorter token stays.
     */
    public static function isTokenLike(string $part): bool
    {
        return strlen($part) >= 32
            && preg_match('~^[A-Za-z0-9_\-]++$~D', $part) === 1
            && strpbrk($part, '0123456789') !== false
            && substr_count($part, '-') + substr_count($part, '_') <= 3
            && ! self::isUuid($part);
    }

    public static function isUuid(string $text): bool
    {
        return preg_match(self::UUID, $text) === 1;
    }
}
