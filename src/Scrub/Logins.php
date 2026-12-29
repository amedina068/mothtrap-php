<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

use Mothtrap\Scrubber;

/**
 * The login of a URL or of a host: "https://ana@example.com:hunter2@host" and
 * "ana:hunter2@host.com", also in percent-encoded text. An email address stays,
 * so these rules must tell a password from the name of an address.
 *
 * @internal
 */
final class Logins
{
    /** The text between the scheme and the login of a URL. JSON text can have "\/". */
    private const URL_START = '~:\\\\*+/\\\\*+/~';

    /** URL_START in percent-encoded text, also when the text is encoded two times. */
    private const ENCODED_URL_START = '~(?::|%(?:25)*+3a)(?:%(?:25)*+2f){2}~i';

    /**
     * "user:password@host.com" with no scheme. The password goes to the last "@"
     * before a host. A match starts at the start of a run of name characters or
     * at \G, so the pattern reads a long run one time.
     */
    private const HOST_LOGIN = '~(?:\G|(?<![A-Za-z0-9._%+\-]))([A-Za-z0-9._%+\-]*+):([^\s:]+)@(?:[A-Za-z0-9\-]+\.)+[A-Za-z]{2,}~';

    /** The user and all the characters that a password and its host can have in percent-encoded text. */
    private const ENCODED_HOST_LOGIN = '~(?:\G|(?<![a-z0-9._+\-]))([a-z0-9._+\-]*+)%(?:25)*+3a'
        . '((?:[a-z0-9._\~+!*$\-]++|(?>%(?:25)*(?:[489a-f][0-9a-f]|2[1-9a-f]|3[0-9b-f]|5[0-9a-f]|6[0-9a-f]|7[0-9a-e])))++)~i';

    private const ENCODED_HOST = '~%(?:25)*+40(?=((?:[a-z0-9\-]+\.)+[a-z]{2,}))~i';

    /** The full host of an address. */
    private const HOST = '~^(?:[A-Za-z0-9\-]+\.)+[A-Za-z]{2,}$~D';

    /** The words before a colon and an address: "to:ana@example.com". */
    private const LABEL = '~(?<![a-z])(?:mailto|emails?|mail|correo|to|from|cc|bcc|customer|contact|recipient|sender|sips?|acct|xmpp)$~iD';

    /** More words before an "=" and an address: "log:user=ana@example.com". */
    private const NAME = '~(?<![a-z])(?:user|username|login|owner|author)$~iD';

    /**
     * The marks between two parts of a text such as "10:30,ana@example.com". A
     * password can also have them.
     */
    private const MARKS = ',;&?#(|';

    /** More marks of a password. In other texts, they are around an address or in a path. */
    private const BRACKETS = ')/[]{}\'"`<>\\';

    /**
     * With one of these passwords, the token is in the place of the user, for
     * example https://TOKEN:x-oauth-basic@github.com.
     */
    private const NO_PASSWORDS = ['', 'x', 'X', 'x-oauth-basic'];

    private const MAX_PORT_DIGITS = 5;

    /** The longest part of a time after its last ":", for example "55.123456+00". */
    private const MAX_SECONDS = 16;

    /** True for a full host: "db.example.com", "localhost" and "10.0.0.5". */
    public static function isHost(string $text): bool
    {
        return strcasecmp($text, 'localhost') === 0 || self::hasHostForm($text) || preg_match('~^[0-9]{1,3}(?:\.[0-9]{1,3}){3}$~D', $text) === 1;
    }

    private static function hasHostForm(string $text): bool
    {
        return preg_match(self::HOST, $text) === 1;
    }

    /**
     * Filters the password of each URL. If the user is an address, or if the
     * login has no password, the full login is filtered: it can be a token. The
     * host stays. Null when PCRE stops at one of its limits.
     *
     * @param  bool  $encoded  The text has "%40" or "%2540" in place of "@".
     */
    public static function ofUrls(string $text, bool $encoded = false): ?string
    {
        $edits = new Edits($text);
        $index = 0;
        while (($isFound = preg_match($encoded ? self::ENCODED_URL_START : self::URL_START, $text, $match, PREG_OFFSET_CAPTURE, $index)) === 1) {
            $found = $match[0][1];
            $start = $index = $found + strlen($match[0][0]);
            if ($found === 0 || ! Ascii::isAlnum($text[$found - 1])) {
                continue;
            }
            [$colon, $password, $at, $hasAddress, $index] = self::readLogin($text, $start, $encoded);
            if ($at === null) {
                continue;
            }
            $from = $start;
            if ($colon !== null && $colon < $at) {
                $user = substr($text, $start, $colon - $start);
                $isName = ! $hasAddress && ! str_contains($user, '%40') && self::isName($user, substr($text, $password, $at - $password));
                $from = $isName ? $password : $start;
            } elseif (strpbrk(substr($text, $start, $at - $start), ',;()[]') !== false) {
                // A list of hosts is not a login.
                continue;
            }
            if ($from < $at && substr($text, $from, $at - $from) !== Scrubber::FILTERED) {
                $edits->replace($from, $at, Scrubber::FILTERED);
            }
        }

        return $isFound === false ? null : $edits->finish();
    }

    /** False when the user of a login is a token. */
    public static function isName(string $user, string $password): bool
    {
        return $user === '' || ! in_array($password, self::NO_PASSWORDS, true);
    }

    /**
     * Reads the login that starts at the index. It goes to the last "@" before a
     * "/", a "?", a "#", a quote or white space.
     *
     * A password can also have these marks, but no white space. So the login goes
     * on after a mark when the text before the mark is not a host or a port, and
     * more text with an "@" follows.
     *
     * @return array{?int, int, ?int, bool, int} The first ":", the index after it, the last "@", true when the user has an "@", and the end.
     */
    private static function readLogin(string $text, int $start, bool $encoded): array
    {
        $colon = $at = null;
        $password = $start;
        $hasAddress = false;
        // The start of the text that isHostPiece() did not read. It is after the last "@",
        // after a ":" or after the last mark.
        $piece = $start;
        $afterColon = false;
        // The text before the last mark is a part of a password.
        $isOpen = false;
        $index = $start;
        $length = strlen($text);
        $stops = "<>@:/?#\"'` \t\n\f\r&" . ($encoded ? '%' : '');
        while (true) {
            $index += strcspn($text, $stops, $index);
            if ($index >= $length) {
                break;
            }
            [$byte, $next] = self::character($text, $index, $encoded);
            if ($byte === '<' || $byte === '>' || strpos(Source::SPACE, $byte) !== false) {
                break;
            }
            if ($encoded && $next === $index + 1 && strpos('&"\'', $byte) !== false) {
                // In encoded text, this mark ends the parameter that has the URL.
                break;
            }
            if ($byte === '@') {
                $at = $index;
                $piece = $next;
                $afterColon = $isOpen = false;
            } elseif ($byte === ':') {
                if (self::startsUrl($text, $next, $encoded)) {
                    break;
                }
                if ($colon === null) {
                    $colon = $index;
                    $password = $next;
                    $hasAddress = $at !== null;
                    $piece = $next;
                    $afterColon = true;
                    $isOpen = false;
                } elseif ($at !== null) {
                    $piece = $next;
                    $afterColon = true;
                    $isOpen = false;
                }
            } elseif (strpos('/?#"\'`', $byte) !== false) {
                if (($at === null && $colon === null) || self::isHostPiece(substr($text, $piece, $index - $piece), $afterColon, $isOpen, $encoded)) {
                    break;
                }
                $piece = $next;
                $isOpen = true;
            }
            $index = $next;
        }

        return [$colon, $password, $at, $hasAddress, min($index, $length)];
    }

    /**
     * True when the text is a host or a port, and not a part of a password.
     *
     * @param  bool  $isOpen  A part of the password is before this text. Then it cannot be a port.
     */
    private static function isHostPiece(string $piece, bool $afterColon, bool $isOpen, bool $encoded): bool
    {
        if (! $afterColon && ! $isOpen && strcasecmp($piece, 'localhost') === 0) {
            return true;
        }
        $read = $encoded ? self::decoded($piece) : $piece;

        return $afterColon ? ! $isOpen && strspn($read, '0123456789[]:\\') === strlen($read) : str_contains($read, '.');
    }

    /**
     * The character at the index and the index after it. In encoded text, "%40"
     * and "%2540" are "@".
     *
     * @return array{string, int}
     */
    private static function character(string $text, int $index, bool $encoded): array
    {
        $byte = $text[$index] ?? '';
        if ($encoded && $byte === '%' && preg_match('~\G%(?:25(?=[0-9a-f]{2}))*+([0-9a-f]{2})~i', $text, $match, 0, $index) === 1) {
            return [(string) hex2bin($match[1]), $index + strlen($match[0])];
        }

        return [$byte, $index + 1];
    }

    /** Decodes a percent-encoded text. */
    private static function decoded(string $text): string
    {
        return preg_replace_callback('~%(?:25(?=[0-9a-f]{2}))*+([0-9a-f]{2})~i', static fn(array $match): string => (string) hex2bin($match[1]), $text) ?? $text;
    }

    /** True for the two "/" of a URL. They come after its first ":". */
    private static function startsUrl(string $text, int $index, bool $encoded): bool
    {
        for ($count = 0; $count < 2; $count++) {
            $index += strspn($text, '\\', $index);
            [$byte, $index] = self::character($text, $index, $encoded);
            if ($byte !== '/') {
                return false;
            }
        }

        return true;
    }

    /**
     * Filters the password of each "user:password@host.com". An address after a
     * label stays, but not before a port or a path: "email:ana@example.com". The
     * rules for a key with a value come first, because they can filter more:
     * "password: a:b@host.com".
     *
     * Null when PCRE stops at one of its limits.
     */
    public static function ofHosts(string $text, bool $encoded = false): ?string
    {
        $edits = new Edits($text);
        $index = 0;
        $limit = $length = strlen($text);
        while (($found = self::findHostLogin($limit === $length ? $text : substr($text, 0, $limit), $index, $encoded)) !== null) {
            if ($found === false) {
                return null;
            }
            [$start, $user, $first, $password, $wholeEnd] = $found;
            if ($limit === $length && ($end = self::stringEnd($password)) !== null) {
                // The text has a login before the end of the string, or no login.
                $index = $start;
                $limit = $first + $end;
                if (self::findHostLogin(substr($text, 0, $limit), $index, $encoded) === null) {
                    $index = $limit;
                    $limit = $length;
                }

                continue;
            }
            $index = $limit < $length ? max($wholeEnd, $limit) : $wholeEnd;
            $limit = $length;
            $end = $first + strlen($password);
            $clear = $encoded ? (string) preg_replace('~[\x80-\xFF]~', '?', self::decoded($password)) : $password;
            [$mark, $next] = self::character($text, $wholeEnd, $encoded);
            $isServer = $mark === '/' || ($mark === ':' && Ascii::isDigits(self::character($text, $next, $encoded)[0]));
            if (! $encoded && self::isList($clear)) {
                // Only the first address of a list can be a login.
                $isServer = false;
                $clear = substr($clear, 0, strcspn($clear, '@'));
                $end = $first + strlen($clear);
            }
            if (strpbrk($clear, self::BRACKETS) !== false) {
                if (! self::isPasswordWithBrackets($user, $clear, $text, $start, $mark)) {
                    // A login can start in this text: "smtp://ana@a.test:hunter2@b.test".
                    $index = $first + strlen($password) - strcspn(strrev($password), $encoded ? '%' : self::BRACKETS);

                    continue;
                }
                $isServer = true;
            }
            if ($user === '' && $start > 0 && $text[$start - 1] === ':' && self::areMailboxes($clear, self::MARKS)) {
                // "Mailer::send(ana@example.com)"
                continue;
            }
            if (self::isPassword($user, $clear, $isServer)) {
                $edits->replace(self::isName($user, $clear) ? $first : $start, $end, Scrubber::FILTERED);
            }
        }

        return $edits->finish();
    }

    /**
     * The start of the login, the user, the start of the password, the password
     * and the end of the host. Null when the text has no login, and false when
     * PCRE stops at one of its limits.
     *
     * @return array{int, string, int, string, int}|false|null
     */
    private static function findHostLogin(string $text, int $index, bool $encoded): array|false|null
    {
        if (! $encoded) {
            $found = preg_match(self::HOST_LOGIN, $text, $match, PREG_OFFSET_CAPTURE, $index);

            return $found === 1
                ? [$match[0][1], $match[1][0], $match[2][1], $match[2][0], $match[0][1] + strlen($match[0][0])]
                : ($found === false ? false : null);
        }
        while (($found = preg_match(self::ENCODED_HOST_LOGIN, $text, $match, PREG_OFFSET_CAPTURE, $index)) === 1) {
            [$rest, $first] = $match[2];
            preg_match_all(self::ENCODED_HOST, $rest, $hosts, PREG_OFFSET_CAPTURE);
            $last = count($hosts[0]) - 1;
            if ($last >= 0 && $hosts[0][$last][1] > 0) {
                return [$match[0][1], $match[1][0], $first, substr($rest, 0, $hosts[0][$last][1]), $first + $hosts[1][$last][1] + strlen($hosts[1][$last][0])];
            }
            $index = $first;
        }

        return $found === false ? false : null;
    }

    /**
     * The end of the string or of the tag that has the login: the first quote in
     * ab","c":1. A quote before more text is a part of a password.
     */
    private static function stringEnd(string $password): ?int
    {
        return preg_match('~["\'`](?=[,;)\]}>\\\\]|$)|<(?=/)~D', $password, $match, PREG_OFFSET_CAPTURE, 1) === 1 ? $match[0][1] : null;
    }

    /**
     * Tells if the text between a colon and an "@" is a password, when it has a
     * mark of BRACKETS. The user starts at $start in $all, and $after is the
     * character after the host.
     */
    private static function isPasswordWithBrackets(string $user, string $text, string $all, int $start, string $after): bool
    {
        $byte = $start > 0 ? $all[$start - 1] : '';
        $isUrl = $byte === '/';
        // "email":"ana@example.com", to:<ana@example.com> and https://a.test/ana@example.com
        if (! $isUrl && strpos(self::BRACKETS, $text[0]) !== false) {
            return false;
        }
        // A key in quotes and a method of a class: "id":7,"ana@example.com" and A::b{ana@a.test}
        if ($user === '' && $byte !== '' && strpos(Source::SPACE . '=,;(@', $byte) === false) {
            return false;
        }
        $mark = strlen($text) - strcspn(strrev($text), self::BRACKETS) - 1;
        $last = substr($text, $mark + 1);
        if ($isUrl) {
            // "https://a.test/a:b/c@d.test" and "http://web:80/users/ana@example.com".
            // The server of a database has no such path.
            $scheme = substr($all, max(0, $start - 9), min(9, $start));
            $isServer = str_ends_with($scheme, '://') && preg_match('~(?:https?|wss?)://$~D', $scheme) !== 1;
            $name = substr($last, strlen($last) - strcspn(strrev($last), '@=,;&?#'));

            // ofUrls() already filtered the login of the URL.
            return ! str_contains($text, Scrubber::FILTERED) && ($isServer || ! self::isMailbox($name));
        }
        if (! self::isMailbox($last)) {
            return true;
        }
        // to:Ana<ana@example.com> and x:'ana@example.com'
        $open = $text[$mark];
        $close = ['<' => '>', '>' => '<', '[' => ']', '{' => '}'][$open] ?? $open;
        if ($open !== '/' && $after === $close) {
            return false;
        }
        $first = substr($text, 0, strcspn($text, self::BRACKETS));
        // "localhost:8080/users/ana@example.com", "app.php:12)ana@example.com" and "10:30]ana@example.com"
        $isHost = str_contains($user, '.') || preg_match('~(?<![a-z])localhost$~iD', $user) === 1;
        $isPort = $isHost && Ascii::isDigits($first) && strlen($first) <= self::MAX_PORT_DIGITS;
        $isTime = Ascii::isDigits($user) && Ascii::isDigits($first[0] ?? '') && strlen($first) <= self::MAX_SECONDS;

        return ! ($isPort || $isTime || preg_match(self::LABEL, $user) === 1);
    }

    /** True for "ana@example.com,eva": a list of addresses with no last host. */
    private static function isList(string $text): bool
    {
        if (strpbrk($text, ',;') === false) {
            return false;
        }
        $parts = explode(',', strtr($text, ';', ','));
        if (! self::isMailbox((string) array_pop($parts))) {
            return false;
        }
        foreach ($parts as $part) {
            [$name, $host] = explode('@', $part, 2) + [1 => ''];
            if (! self::isMailbox($name) || ! self::hasHostForm($host)) {
                return false;
            }
        }

        return true;
    }

    /** True when the text between a colon and the "@" of a host is not the name of an address. */
    private static function isPassword(string $user, string $text, bool $isServer): bool
    {
        if ($isServer) {
            return true;
        }
        if (($user === '' || preg_match(self::LABEL, $user) === 1) && self::areMailboxes($text, ',;')) {
            return false;
        }
        if (strpbrk($text, self::MARKS) === false) {
            // "log:email=ana@example.com"
            $parts = explode('=', $text, 2);
            $isName = isset($parts[1]) && (preg_match(self::LABEL, $parts[0]) === 1 || preg_match(self::NAME, $parts[0]) === 1);

            return ! $isName || ! self::isMailbox($parts[1]);
        }
        $start = strlen($text) - strcspn(strrev($text), self::MARKS);
        $before = substr($text, 0, $start - 1);
        $last = substr($text, $start);
        if (str_contains($last, '=')) {
            // "status:active,owner=ana@example.com"
            [$name, $value] = explode('=', $last, 2);

            return preg_match('~^[A-Za-z_]{2,}$~D', $name) !== 1 || ! self::isMailbox($value);
        }
        // "10:30:55.123Z,ana@example.com" and "db.test:5432,ana@example.com"
        $isTime = Ascii::isDigits($user) && strlen($before) <= self::MAX_SECONDS && preg_match('~^[0-9][0-9.+\-Z]*$~D', $before) === 1;
        $isPort = str_contains($user, '.') && Ascii::isDigits($before) && strlen($before) <= self::MAX_PORT_DIGITS;

        return ! (($isTime || $isPort) && self::isMailbox($last));
    }

    private static function areMailboxes(string $text, string $marks): bool
    {
        foreach (explode(',', strtr($text, $marks, str_repeat(',', strlen($marks)))) as $part) {
            if (! self::isMailbox($part)) {
                return false;
            }
        }

        return true;
    }

    /**
     * True for a text that looks like the name of a mailbox. A text with upper
     * case, lower case and digits looks like a password.
     */
    private static function isMailbox(string $text): bool
    {
        return preg_match('~^[A-Za-z0-9._%+\-]+$~D', $text) === 1
            && ! (preg_match('~[A-Z]~', $text) === 1 && preg_match('~[a-z]~', $text) === 1 && preg_match('~[0-9]~', $text) === 1);
    }
}
