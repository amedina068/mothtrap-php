<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

use Mothtrap\Scrubber;

/**
 * The key rules for JSON text. The text can have no end, because the SDK cut it.
 *
 * @internal
 */
final class Json
{
    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * The maximum number of JSON strings in JSON strings. A deeper one becomes
     * [Filtered]: each level can double the backslashes of the levels in it.
     */
    private const MAX_STRING_DEPTH = 4;

    /** The maximum number of parents that keys() remembers. */
    private const MAX_DEPTH = 512;

    /**
     * The value of JSON text. An object is a stdClass, so an empty object is not
     * an empty list.
     *
     * @return array{bool, mixed} False when the text is not JSON.
     */
    public static function decode(string $text): array
    {
        $value = json_decode($text, false, 128);

        return [$value !== null || trim($text, " \t\n\r") === 'null', $value];
    }

    public static function encode(mixed $value): ?string
    {
        $json = json_encode($value, self::FLAGS | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json === false ? null : $json;
    }

    /**
     * True for a text that starts as a JSON object, a JSON array or a JSON string.
     * An app that encodes JSON text two times makes a JSON string.
     */
    public static function isJson(string $text): bool
    {
        $start = strspn($text, " \t\n\v\f\r");
        $byte = $text[$start] ?? '';
        if ($byte === '"') {
            $bytes = new Source($text);
            $next = $bytes->at($bytes->skipSpace(self::stringEnd($bytes, $start)));

            return $next === '' || $next === ':' || $next === ',';
        }

        return ($byte === '{' || $byte === '[') && substr_compare($text, Scrubber::FILTERED, $start, strlen(Scrubber::FILTERED)) !== 0;
    }

    /**
     * True for JSON text whose quotes have backslashes, for example {\"session\":\"x\"}.
     * A tool that writes a JSON string with no quotes around it makes such a text.
     * keys() cannot read it.
     */
    public static function isEscaped(string $text): bool
    {
        return preg_match('~^[{\[][\s{\[]*+\\\\~', $text) === 1;
    }

    /**
     * The index after the JSON at the start of the text. Other text can come after
     * it, for example {"id":5} password="x". There, a quote is not a quote of JSON.
     * The JSON can be many objects, for example one on each line.
     */
    public static function end(Source $bytes): int
    {
        $depth = 0;
        $index = 0;
        while ($index < $bytes->length) {
            $index += strcspn($bytes->text, '"\'{}[]', $index);
            $byte = $bytes->at($index);
            if ($byte === '') {
                break;
            }
            if ($byte === '"') {
                $index = self::stringEnd($bytes, $index);

                continue;
            }
            if ($byte === "'") {
                // A quote after a sign of JSON starts a string.
                $before = $bytes->at($index - 1 - $bytes->back(0, $index, Source::SPACE));
                $index = $before !== '' && str_contains(':,[{', $before) ? Fields::quoteEnd($bytes, $index) : $index + 1;

                continue;
            }
            if ($byte === '{' || $byte === '[') {
                $depth++;
            } elseif ($depth === 1) {
                $next = $bytes->at($bytes->skipSpace($index + 1));
                // user[token]=x and "user[token]" are keys.
                $after = $bytes->at($index + 1);
                if ($after !== '"' && $after !== '=' && $next !== '' && ! str_contains('{[,', $next)) {
                    $bytes->count($index);

                    return $index + 1;
                }
                $depth = 0;
            } else {
                $depth = max(0, $depth - 1);
            }
            $index++;
        }
        $bytes->count($bytes->length);

        return $bytes->length;
    }

    /**
     * Applies the key rules to JSON text. Each "key": value with a sensitive key
     * gets "key": "[Filtered]". The value can be a string, an object, an array or a
     * scalar, and it can end at the end of the text.
     *
     * @param  string  $parent  The key that has the text. An array gives its own key to its items.
     * @param  bool  $body  The text is a request body, and each value of a sensitive key changes. Else null and the other values of Fields::stays() stay.
     * @param  int  $depth  The number of JSON strings around the text.
     */
    public static function keys(string $text, string $parent, bool $body, int $depth, Rules $rules): string
    {
        $bytes = new Source($text);
        if (! $body) {
            // A body is JSON up to its end, also when it is not correct JSON.
            $bytes->length = self::end($bytes);
        }
        $edits = new Edits($text);
        // The parent, the rules and the start of each object and array around the index.
        $outer = [];
        $tooDeep = 0;
        $blockStart = 0;
        // The last key. It is the parent of the next object or array.
        $last = $parent;
        $states = $isOauth = null;
        $index = 0;
        while (($found = $bytes->find($index, $bytes->length, '"{}[]')) !== null) {
            $index = $found;
            $byte = $text[$index];
            if ($byte === '{' || $byte === '[') {
                if (count($outer) < self::MAX_DEPTH) {
                    $outer[] = [$parent, $rules, $blockStart];
                    $rules = $rules->under($last);
                    $parent = $last;
                    $blockStart = $index;
                } else {
                    $tooDeep++;
                }
                $index++;

                continue;
            }
            if ($byte !== '"') {
                if ($tooDeep > 0) {
                    $tooDeep--;
                } elseif ($outer !== []) {
                    [$parent, $rules, $blockStart] = array_pop($outer);
                    $last = $parent;
                }
                $index++;

                continue;
            }
            $end = self::stringEnd($bytes, $index);
            $colon = $bytes->skipSpace($end);
            if ($bytes->isOver()) {
                break;
            }
            $quoted = $bytes->part($index, $end);
            if ($bytes->at($colon) !== ':') {
                $filtered = self::string($quoted, $last, $depth, $rules);
                if ($filtered !== null) {
                    $edits->replace($index, $end, $filtered);
                }
                $index = $end;

                continue;
            }
            $key = self::keyText($quoted);
            // "a":="x" is not JSON, and its value is "x".
            $sign = $bytes->at($colon + 1) === '=' ? 1 : 0;
            $start = $bytes->skipSpace($colon + 1 + $sign);
            $first = $bytes->at($start);
            $secret = $rules->rule($key, $parent);
            if (in_array($secret, [Secret::No, Secret::Random], true) && ! $rules->isInput && Keys::isCode($key) && ($isOauth ??= Fields::hasOauth($text))) {
                $secret = $rules->ofInput()->rule($key, $parent);
            }
            if ($secret === Secret::Random) {
                $value = match ($first) {
                    // PHP writes "/" as "\/".
                    '"' => str_replace('\/', '/', substr($bytes->part($start, self::stringEnd($bytes, $start)), 1, -1)),
                    '{', '[' => self::decode($bytes->part($start, self::valueEnd($bytes, $start)))[1],
                    default => '',
                };
                if ($bytes->isOver()) {
                    break;
                }
                $secret = Facts::isRandomField($key, $value) ? Secret::Yes : Secret::No;
            }
            if ($secret === Secret::Unclear) {
                $hasState = Keys::isCode($key) && isset(($states ??= self::objectsWithState($bytes))[$blockStart]);
                $facts = new Facts($key, $parent, $hasState);
                $isSecret = $first === '{' ? $facts->isSecretObject() : null;
                if ($isSecret === null) {
                    $value = $bytes->part($start, self::valueEnd($bytes, $start));
                    [$isValid, $decoded] = self::decode($value);
                    $isSecret = match (true) {
                        $isValid => $facts->holdsSecret($decoded),
                        // A list or an object with no end.
                        $first === '[' || $first === '{' => true,
                        default => $facts->isSecretText(trim($value, '"')),
                    };
                }
                if ($bytes->isOver()) {
                    break;
                }
                $secret = $isSecret ? Secret::Yes : Secret::No;
            }
            if ($secret !== Secret::No && ($secret !== Secret::NotObject || $first !== '{')) {
                $end = self::secretEnd($bytes, $start, $sign === 1);
                if ($bytes->isOver()) {
                    break;
                }
                $value = $bytes->part($start, $end);
                $isScalar = ! in_array($first, ['"', '{', '['], true) || $value === '';
                // The status of an answer is not a code of one use.
                $isStatus = $secret === Secret::Common && preg_match('~^-*+(?=[^0-9]{0,2}[0-9]).{1,3}$~sD', $value) === 1;
                if (($body || ! $isScalar || ! ($isStatus || $value === '' || Fields::stays($key, $value)))
                    && ! self::isPlain($bytes, $value, $end, $key, $rules)) {
                    $edits->replace($start, $end, '"' . Scrubber::FILTERED . '"');
                    $index = max($end, $start + 1);

                    continue;
                }
            }
            // A list in PHP can be an object with the keys "0", "1" and more.
            $last = match (true) {
                $key === '' || Ascii::isDigits($key) => $parent,
                strlen($key) > Keys::MAX_PARENT => '',
                default => $key,
            };
            $index = $colon + 1;
        }
        if ($bytes->isOver()) {
            // The rules did not read the text after this index.
            $edits->replace($index, strlen($text), Scrubber::FILTERED);
        }

        return $edits->finish();
    }

    private static function secretEnd(Source $bytes, int $start, bool $isAssigned): int
    {
        $isString = $bytes->at($start) === '"';
        $end = $isAssigned && $isString ? Fields::quoteEnd($bytes, $start) : self::valueEnd($bytes, $start);
        // "a": "token": "x" is not JSON. There, the value is a key. In
        // "a": b {"token":"x", the value ends at the second quote of the key.
        while ($isString || $bytes->at($end) === '"') {
            $colon = $bytes->skipSpace($isString ? $end : $end + 1);
            $next = $bytes->skipSpace($colon + 1);
            if ($bytes->at($colon) !== ':' || $bytes->at($next) !== '"') {
                break;
            }
            $end = self::valueEnd($bytes, $next);
        }

        return $end;
    }

    /**
     * The start of each object that has the key "state". keys() calls it one time
     * for a text, because "state" can come after "code".
     *
     * @return array<int, true>
     */
    private static function objectsWithState(Source $bytes): array
    {
        $objects = [];
        $outer = [];
        $tooDeep = 0;
        $block = 0;
        $index = 0;
        while (($found = $bytes->find($index, $bytes->length, '"{}[]')) !== null) {
            $index = $found + 1;
            $byte = $bytes->at($found);
            if ($byte === '{' || $byte === '[') {
                if (count($outer) < self::MAX_DEPTH) {
                    $outer[] = $block;
                    $block = $found;
                } else {
                    $tooDeep++;
                }
            } elseif ($byte !== '"') {
                if ($tooDeep > 0) {
                    $tooDeep--;
                } else {
                    $block = array_pop($outer) ?? $block;
                }
            } else {
                $index = self::stringEnd($bytes, $found);
                if (self::keyText($bytes->part($found, $index)) === Rules::STATE && $bytes->at($bytes->skipSpace($index)) === ':') {
                    $objects[$block] = true;
                }
            }
        }

        return $objects;
    }

    /**
     * True for true, false, null and an empty value, also as a text in quotes. More
     * text after the value is not JSON, so the value is then not clear. A word of
     * the app filters each value.
     */
    private static function isPlain(Source $bytes, string $value, int $end, string $key, Rules $rules): bool
    {
        $isText = strlen($value) > 1 && $value[0] === '"' && $value[-1] === '"';
        if (! ($isText ? Fields::isPlainText(substr($value, 1, -1)) : $value !== '' && Fields::isPlainValue($value)) || $rules->hasProjectWord($key)) {
            return false;
        }
        $next = $bytes->at($bytes->skipSpace($end));

        return $next === '' || $next === ',' || $next === '}' || $next === ']';
    }

    /**
     * Scrubs the text in a JSON string that has its own quotes. It returns the new
     * JSON string, or null when the text does not change.
     *
     * A text can write a backslash and a quote as \u005c and \u0022. The new JSON
     * string has the short form, so many levels of JSON in JSON make it much longer
     * than the text. Thus the depth and the length have a limit.
     */
    private static function string(string $quoted, string $parent, int $depth, Rules $rules): ?string
    {
        if (! str_contains($quoted, '\\')) {
            return null;
        }
        $decoded = json_decode($quoted);
        $isClosed = is_string($decoded);
        $decoded = $isClosed ? $decoded : self::openString(substr($quoted, 1));
        if (! str_contains($decoded, '"')) {
            return null;
        }
        if ($depth >= self::MAX_STRING_DEPTH) {
            return '"' . Scrubber::FILTERED . '"';
        }
        $scrubbed = Fields::filter($decoded, $parent, $depth + 1, $rules->under($parent));
        $json = $scrubbed === $decoded ? null : self::encode($scrubbed);
        if ($json === null) {
            return null;
        }
        if (strlen($json) > 4 * strlen($quoted) + 64) {
            return '"' . Scrubber::FILTERED . '"';
        }

        return $isClosed || self::isClosed($quoted) ? $json : substr($json, 0, -1);
    }

    /** True when the last quote ends the string. */
    private static function isClosed(string $quoted): bool
    {
        $text = substr($quoted, 0, -1);

        return strlen($quoted) > 1 && $quoted[-1] === '"' && (strlen($text) - strlen(rtrim($text, '\\'))) % 2 === 0;
    }

    /**
     * Decodes the usual escapes of a string that is not valid, for example because
     * the text is cut. Another escape stays.
     */
    private static function openString(string $text): string
    {
        return strtr(self::isClosed($text) ? substr($text, 0, -1) : $text, ['\\\\' => '\\', '\"' => '"', '\/' => '/', '\n' => "\n", '\r' => "\r", '\t' => "\t", '\u0022' => '"']);
    }

    /** The text of a JSON key, from the key with its quotes. A key that does not decode keeps its raw text. */
    private static function keyText(string $quoted): string
    {
        $key = str_contains($quoted, '\\') ? json_decode($quoted) : null;

        return is_string($key) ? $key : trim($quoted, '"');
    }

    /** The index after the JSON string that starts at the index. A string with no end goes to the end of the text. */
    private static function stringEnd(Source $bytes, int $start): int
    {
        $length = $bytes->length;
        if ($bytes->isOver()) {
            return $length;
        }
        $index = $start + 1;
        while ($index < $length) {
            $index += strcspn($bytes->text, '\\"', $index, $length - $index);
            if ($bytes->at($index) === '"') {
                $index++;
                break;
            }
            $index += 2;
        }
        $end = min($index, $length);
        $bytes->count(max(0, $end - $start));

        return $end;
    }

    /**
     * The index after the JSON value that starts at the index. An object or an array
     * ends at its closing bracket, or at the end of the text. A scalar ends before
     * ",", "}", "]" or white space. A value that is not JSON ends at the end of the
     * line at the latest. The "]" of user[token] is a part of it.
     */
    public static function valueEnd(Source $bytes, int $start): int
    {
        $byte = $bytes->at($start);
        if ($byte === '') {
            return $start;
        }
        if ($byte === '"') {
            return self::stringEnd($bytes, $start);
        }
        if ($byte === '{' || $byte === '[') {
            return self::blockEnd($bytes, $start);
        }
        $word = self::scalarEnd($bytes, $start, true);
        $next = $bytes->skipSpace($word);
        $after = $bytes->at($next);
        if ($after === '' || str_contains(',}]"', $after) || str_contains($bytes->part($word, $next), "\n") || Fields::stays('', $bytes->part($start, $word))) {
            return $word;
        }

        // "password": two words is not JSON.
        return self::scalarEnd($bytes, $start, false);
    }

    private static function blockEnd(Source $bytes, int $start): int
    {
        $depth = 0;
        $index = $start;
        while ($index < $bytes->length) {
            $index += strcspn($bytes->text, '"{}[]', $index, $bytes->length - $index);
            $byte = $bytes->at($index);
            if ($byte === '"') {
                $index = self::stringEnd($bytes, $index);

                continue;
            }
            if ($byte === '{' || $byte === '[') {
                $depth++;
            } elseif ($byte !== '') {
                $depth = max(0, $depth - 1);
                if ($depth === 0) {
                    $bytes->count($index - $start);

                    return $index + 1;
                }
            }
            $index++;
        }
        $bytes->count($bytes->length - $start);

        return $bytes->length;
    }

    /**
     * The index after a value with no quote at its start.
     *
     * @param  bool  $word  The value ends at white space, and not only at the end of the line.
     */
    private static function scalarEnd(Source $bytes, int $start, bool $word): int
    {
        $stops = "[],}\n\r\"'`\\" . ($word ? " \t\f" : '');
        $index = $start;
        $open = 0;
        while ($index < $bytes->length) {
            $index += strcspn($bytes->text, $stops, $index, $bytes->length - $index);
            $byte = $bytes->at($index);
            if ($byte === '') {
                break;
            }
            $before = $index > $start ? $bytes->at($index - 1) : '';
            if ($byte === '[') {
                $open++;
            } elseif ($byte === ']' && $open > 0) {
                $open--;
            } elseif ($byte === '"' && $before !== '') {
                $after = $bytes->at($index + 1);
                if ($before === '=' && $after !== '' && ! str_contains(',}]', $after)) {
                    // a="b c" is one value.
                    $index = Fields::quoteEnd($bytes, $index);

                    continue;
                }
                // a"b is one value, and a "b" is a value and a key.
                if (str_contains(Source::SPACE, $before) || ! Ascii::isAlnum($after)) {
                    break;
                }
            } elseif ($byte === "'" || $byte === '`' || $byte === '\\') {
                if ($index === $start || $before === '=') {
                    $index = Fields::quoteEnd($bytes, $index);

                    continue;
                }
            } else {
                break;
            }
            $index++;
        }
        $end = min($index, $bytes->length);
        $bytes->count(max(0, $end - $start));

        return $end;
    }
}
