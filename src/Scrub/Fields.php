<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

use Mothtrap\Scrubber;

/**
 * The rules for a key with a value in a text: "password": "x", password=x,
 * password: x, <password>x</password> and --password x. The key rules decide
 * which value becomes [Filtered].
 *
 * The scan looks for the sign between a key and its value, and then reads the
 * key before the sign and the value after it. A key ends at the sign before it,
 * and the scan goes on after a value that it filters. So each rule reads a
 * character a fixed number of times. Source stops a hostile text that finds an
 * exception.
 *
 * @internal
 */
final class Fields
{
    /** The maximum length of a key in quotes and of a value in parentheses. */
    private const MAX_SHORT = 256;

    private const QUOTES = '"\'`';

    private const LOWER = 'abcdefghijklmnopqrstuvwxyz';

    private const ALNUM = self::LOWER . 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    /** The bytes of a letter that is not ASCII. */
    private const HIGH = "\x80\x81\x82\x83\x84\x85\x86\x87\x88\x89\x8A\x8B\x8C\x8D\x8E\x8F\x90\x91\x92\x93\x94\x95\x96\x97\x98\x99\x9A\x9B\x9C\x9D\x9E\x9F"
        . "\xA0\xA1\xA2\xA3\xA4\xA5\xA6\xA7\xA8\xA9\xAA\xAB\xAC\xAD\xAE\xAF\xB0\xB1\xB2\xB3\xB4\xB5\xB6\xB7\xB8\xB9\xBA\xBB\xBC\xBD\xBE\xBF"
        . "\xC0\xC1\xC2\xC3\xC4\xC5\xC6\xC7\xC8\xC9\xCA\xCB\xCC\xCD\xCE\xCF\xD0\xD1\xD2\xD3\xD4\xD5\xD6\xD7\xD8\xD9\xDA\xDB\xDC\xDD\xDE\xDF"
        . "\xE0\xE1\xE2\xE3\xE4\xE5\xE6\xE7\xE8\xE9\xEA\xEB\xEC\xED\xEE\xEF\xF0\xF1\xF2\xF3\xF4\xF5\xF6\xF7\xF8\xF9\xFA\xFB\xFC\xFD\xFE\xFF";

    /** The bytes of a key with no quotes. */
    private const NAME = self::ALNUM . '_.-$%~[]' . self::HIGH;

    /** A value can go on after a mark when one of these bytes comes next. */
    private const MORE = self::ALNUM . '!$#@%^*_+-/~' . self::HIGH;

    /** The bytes that can end a value with no quotes. */
    private const BARE_STOPS = "<>&,;()[]{}\"'`\\" . Source::SPACE;

    /**
     * The rules of a form and the casts of a model, for example
     * 'password' => 'required|min:8'. The source lines of a frame have them.
     */
    private const FIELD_RULE = '(?:required|nullable|sometimes|bail|present|filled|string|confirmed|current_password|hashed|encrypted|integer|numeric|array|boolean'
        . '|(?:min|max|size|digits|between|digits_between):[\d,]{1,12}|(?:required_(?:if|unless|with|without)|same|different|exists|unique):[a-z_.,]{1,64})';

    private const FIELD_RULES = '~^' . self::FIELD_RULE . '(?:\|' . self::FIELD_RULE . ')*+$~D';

    private const SCHEMES = ['basic', 'bearer', 'token', 'apikey', 'negotiate', 'ntlm'];

    /** The words of a sentence about an option, for example "The --token option is required". */
    /** The start of a variable or of a placeholder in a source line. */
    private const SOURCE_STOPS = '$%{<';

    private const PROSE = '~^(?:(?:a|an|and|are|argument|as|at|by|can|cannot|does|flag|for|found|has|if|in|is|must|needs|not|of|on'
        . '|options?|or|parameter|requires|the|to|value|was|when|will|with|without)(?![A-Za-z0-9]))?[!-/:-@\[-`{-\~]*$~D';

    private readonly Source $bytes;

    private readonly Edits $edits;

    /** The end of the JSON at the start of the text. */
    private int $jsonEnd = 0;

    /** True when the text has a parameter of an OAuth request. */
    private ?bool $oauth = null;

    /** @var array{int, int, bool} The start and the end of the last value that isParameter() read, and true when "&name=" comes after it. */
    private array $nextPair = [0, 0, false];

    /** The end of the last value that the scan filtered. No key starts before it. */
    private int $floor = 0;

    /** No "key: value" before this index has a secret value. */
    private int $clear = 0;

    /** No ")" comes between a value and this index. */
    private int $noClose = 0;

    /** No "=" comes between a "Digest" header and this index. */
    private int $noEqual = 0;

    /** Each header value that starts before this index has [Filtered]. */
    private int $headerClear = 0;

    /** @var array{int, int, ?int} The start and the end of the last text with no white space that lastAt() read, and the index of its last "@". */
    private array $lastRun = [0, 0, null];

    /** @var array{int, string} The last index that stringAt() read, and the quote of the text that has it. */
    private array $lineString = [0, ''];

    private function __construct(string $text, private readonly Rules $rules)
    {
        $this->bytes = new Source($text);
        $this->edits = new Edits($text);
    }

    /**
     * Applies the key rules to free text. JSON text also gets the rules of
     * Json::keys(), which know the parent of a key.
     *
     * @param  int  $depth  The number of JSON strings around the text.
     */
    public static function filter(string $text, string $parent, int $depth, Rules $rules): string
    {
        if ($rules->isSource || Json::isEscaped($text) || ! Json::isJson($text)) {
            return (new self($text, $rules))->scan();
        }
        $scan = new self(Json::keys($text, $parent, false, $depth, $rules), $rules);
        $scan->jsonEnd = Json::end($scan->bytes);

        return $scan->scan();
    }

    private function scan(): string
    {
        $bytes = $this->bytes;
        $text = $bytes->text;
        $index = 0;
        while (($at = $bytes->find($index, $bytes->length, ':=')) !== null) {
            // After the limit, run() returns the rest of the text, and "::" and
            // "==" jump over it. So the check comes before each jump.
            if ($bytes->isOver()) {
                break;
            }
            $after = $bytes->at($at + 1);
            $sign = $text[$at];
            if ($sign === ':') {
                if ($after === ':') {
                    $index = $at + $bytes->run($at, ':');

                    continue;
                }
                $sign = $after === '=' ? ':=' : ':';
            } elseif ($after === '>') {
                $sign = '=>';
            } elseif ($after === '=') {
                // "a == b" and "a === b" compare two values. But the value of
                // "token==x" is "=x".
                $end = $at + $bytes->run($at, '=');
                if ($at === 0 || self::isSpace($text[$at - 1]) || self::isSpace($bytes->at($end))) {
                    $index = $end;

                    continue;
                }
            }
            $index = $at + strlen($sign);
            $key = $this->key($at, $sign);
            $end = null;
            if ($key !== null && $this->isSecret($key, $sign, $index)) {
                if ($key->secret === Secret::Unclear) {
                    $key->secret = Secret::Yes;
                } elseif ($key->secret === Secret::Random) {
                    $key->secret = Secret::Common;
                }
                $end = $this->value($key, $sign, $index);
            }
            if ($bytes->isOver()) {
                break;
            }
            if ($end !== null) {
                $this->floor = $index = $end;
            } elseif ($after === '=') {
                $index = $at + 1 + $bytes->run($at + 1, '=');
            }
        }
        if ($bytes->isOver()) {
            // The rules did not read the text after the last sign.
            $this->edits->replace($index, $bytes->length, Scrubber::FILTERED);
        }

        return $this->edits->finish();
    }

    /** True for white space and for the end of the text. */
    private static function isSpace(string $byte): bool
    {
        return $byte === '' || str_contains(Source::SPACE, $byte);
    }

    private static function isQuote(string $byte): bool
    {
        return $byte === '"' || $byte === "'" || $byte === '`';
    }

    /**
     * The quote at the index with the backslashes before it, or null. A quote in
     * JSON text that is a string of other JSON text has one or more of them.
     */
    private static function quoteAt(Source $bytes, int $index): ?string
    {
        $slashes = $bytes->run($index, '\\');

        return self::isQuote($bytes->at($index + $slashes)) ? $bytes->part($index, $index + $slashes + 1) : null;
    }

    /** The number of bytes before the end, and not before the floor, that are in the list. */
    private function back(int $end, string $list): int
    {
        return $this->bytes->back($this->floor, $end, $list);
    }

    /** Reads the sensitive key that ends before the sign. */
    private function key(int $signAt, string $sign): ?Key
    {
        $bytes = $this->bytes;
        $space = $this->back($signAt, Source::SPACE);
        $end = $signAt - $space;
        if ($end <= $this->floor) {
            return null;
        }
        if ($bytes->at($end - 1) === ')') {
            if ($sign === '=' && $bytes->at($signAt + 1) === '(') {
                return $this->column($end - 1);
            }
            $end--;
        }
        if ($end > $this->floor && self::isQuote($bytes->at($end - 1))) {
            return $this->quotedKey($end, $space > 0, $sign);
        }
        if ($space > 0 && strpbrk($bytes->part($end, $signAt), "\r\n") !== false) {
            return null;
        }
        $start = $end - $this->back($end, self::NAME);
        $name = $bytes->part($start, $end);
        if ($name === '') {
            return null;
        }
        $secret = $this->rules->textRule($name);
        // "access key: x" and "security code = x".
        if ($secret !== Secret::Yes && $start > $this->floor + 1 && $bytes->at($start - 1) === ' '
            && in_array(strtolower($name), ['key', 'code', 'number', 'id'], true)) {
            $two = $bytes->part($start - 1 - $this->back($start - 1, self::NAME), $end);
            if (strlen($two) <= self::MAX_SHORT && $this->rules->textRule($two) === Secret::Yes) {
                $name = $two;
                $secret = Secret::Yes;
            }
        }
        if ($secret !== Secret::Yes && str_contains($name, '%5')) {
            $name = str_ireplace(['%5B', '%5D'], ['[', ']'], $name);
            // Only a query and a form have these escapes.
            $secret = $this->rules->ofInput()->textRule($name);
        }
        if (in_array($secret, [Secret::No, Secret::Random], true) && $this->isParameter($name, $start, $signAt, $sign)) {
            $secret = $this->rules->ofInput()->textRule($name);
        }

        return $secret === Secret::No ? null : new Key($name, $secret, null, $space > 0, $bytes->at($start - 1));
    }

    /** Looks at the value of a key when the name does not tell enough. The value starts at or after the index. */
    private function isSecret(Key $key, string $sign, int $at): bool
    {
        $bytes = $this->bytes;
        $value = null;
        if ($this->rules->isSource && ! $this->isSourceSecret($key, $sign, $at)) {
            return false;
        }
        if ($sign === ':' && $key->quote === '"' && $at <= $this->jsonEnd) {
            // Json::keys() knows the parent "errors" of "password": ["The password is too short."].
            $start = $bytes->skipSpace($at);
            [$isValid, $value] = Json::decode($bytes->part($start, Json::valueEnd($bytes, $start)));
            if ($isValid && self::isMessage($value)) {
                return false;
            }
            if ($isValid && $key->secret === Secret::Unclear) {
                return (new Facts($key->name, ''))->holdsSecret($value);
            }
        }
        if ($key->secret !== Secret::Unclear && $key->secret !== Secret::Random) {
            return true;
        }
        // The start of a value tells if it is random.
        $start = $bytes->skipSpace($at);
        $quote = self::quoteAt($bytes, $start);
        $rest = substr($bytes->text, $start + strlen((string) $quote), self::MAX_SHORT);
        $value = substr($rest, 0, strcspn($rest, $quote === null ? Source::SPACE . self::QUOTES : $quote[-1]));
        $value = $quote === null ? self::firstValue($value) : $value;
        if ($key->secret === Secret::Random && $quote !== null && $quote[0] === '\\') {
            // In JSON text that is a JSON string, a backslash is before the last quote and before "/".
            $value = rtrim((string) preg_replace('~(?<!\\\\)\\\\++/~', '/', $value), '\\');
        }

        return $key->secret === Secret::Random ? Facts::isRandomField($key->name, $value) : (new Facts($key->name, ''))->isSecretText($value);
    }

    /**
     * True when a sensitive key in a source line can have a secret. In
     * $token = $request->token(), the value is code.
     */
    private function isSourceSecret(Key $key, string $sign, int $at): bool
    {
        $bytes = $this->bytes;
        if ($key->quote !== null && strpbrk($key->name, '()$') !== false) {
            // The code between two texts, for example in 'a' . $token . ':'.
            return false;
        }
        if ($key->quote !== null && $sign === ':') {
            return self::quoteAt($bytes, $bytes->skipSpace($at)) !== null;
        }
        if ($key->quote === null) {
            $first = $bytes->at($at);
            $isValue = $first !== '' && (! str_contains(Source::SPACE . self::SOURCE_STOPS, $first) || preg_match('~^%[0-9a-f]{2}~i', $bytes->part($at, $at + 3)) === 1);
            if ($sign === '=' && ! $key->spaced && $isValue) {
                // Also in connect(token=token): the name can be the secret in a script.
                return true;
            }
            if ($sign === ':') {
                // "password: hunter2" in a file that is not code. prose() looks at the value.
                return Ascii::isAlnum($bytes->at($at + $bytes->run($at, " \t"))) || self::quoteAt($bytes, $at) !== null;
            }
        }

        return ($sign !== '=>' || $this->rules->hasStrong($key->name)) && $this->isLiteral($key, $sign, $at);
    }

    /**
     * True when the value in a source line is a text, for example $token = 'x' and
     * connect('token=x').
     */
    private function isLiteral(Key $key, string $sign, int $at): bool
    {
        $bytes = $this->bytes;
        $string = $this->stringAt($at - strlen($sign));
        $value = $bytes->skipSpace($at);
        $quote = self::quoteAt($bytes, $value);
        if ($quote !== null) {
            // In trim($token, '='), the quote ends the text.
            return $quote !== $string || (! $key->spaced && Ascii::isAlnum($bytes->at($value + strlen($quote))));
        }

        return $string !== '' && $sign !== '=>' && strcspn($bytes->text, self::SOURCE_STOPS, $value, 1) === 1;
    }

    /** The quote of the text in the source line that has the index, or an empty text. */
    private function stringAt(int $index): string
    {
        $text = $this->bytes->text;
        [$at, $quote] = $this->lineString;
        while ($at < $index) {
            $at += strcspn($text, $quote === '' ? self::QUOTES : '\\' . $quote, $at, $index - $at);
            if ($at < $index) {
                if ($text[$at] === '\\') {
                    $at++;
                } else {
                    $quote = $quote === '' ? $text[$at] : '';
                }
                $at++;
            }
        }
        $this->lineString = [$at, $quote];

        return $quote;
    }

    /** True for a message or a rule of a validation, and for a list of them. */
    private static function isMessage(mixed $value): bool
    {
        if (is_string($value)) {
            return Facts::isMessage($value) || Facts::isShortMessage($value);
        }
        if ($value === [] || ! Rules::isList($value)) {
            return false;
        }
        /** @var list<mixed> $value */
        foreach ($value as $item) {
            if (! self::isMessage($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The value before the next "key=" and before the marks of a sentence:
     * "bcrypt" in "password_type=bcrypt,user=ana".
     */
    private static function firstValue(string $text): string
    {
        $end = preg_match('~&|[,;](?=[A-Za-z0-9_.\-$%\~\[\]\x80-\xFF]++=)~', $text, $match, PREG_OFFSET_CAPTURE) === 1 ? $match[0][1] : strlen($text);

        return rtrim(substr($text, 0, $end), ',;.)]}');
    }

    /**
     * True when "code" or "key" before a sign is a parameter of a query or a
     * form, for example in "/login?code=x", in "code=x&state=y" and in the text
     * of an OAuth request. In other texts, "code=card_declined" is the cause of
     * an error.
     */
    private function isParameter(string $name, int $start, int $signAt, string $sign): bool
    {
        if ($this->rules->isInput || ! Keys::isCodeOrKey($name)) {
            return false;
        }
        $bytes = $this->bytes;
        $before = $bytes->at($start - 1);
        if ($before === '?' || $before === '&' || $before === '#' || ($before === ';' && $bytes->part($start - 5, $start) === '&amp;')) {
            return true;
        }
        if ($sign === '=') {
            [$from, $to, $isPair] = $this->nextPair;
            // Many keys can have the same text after them. The scan reads it one time.
            if ($signAt + 1 < $from || $signAt + 1 > $to) {
                $from = $signAt + 1;
                $to = $from + $bytes->runTo($from, '&,;<>' . self::QUOTES . Source::SPACE);
                $next = $to + 1 + $bytes->run($to + 1, self::NAME);
                $isPair = $bytes->at($to) === '&' && $bytes->at($next) === '=';
                $this->nextPair = [$from, $to, $isPair];
            }
            if ($isPair) {
                return true;
            }
        }

        return Keys::isCode($name) && $this->isOauth();
    }

    private function isOauth(): bool
    {
        return $this->oauth ??= self::hasOauth($this->bytes->text);
    }

    /** True for a text with a parameter that comes with the "code" of an OAuth request. */
    public static function hasOauth(string $text): bool
    {
        return str_contains($text, 'grant_type') || str_contains($text, 'redirect_uri') || str_contains($text, 'code_verifier');
    }

    /** Reads a key in quotes. The end is the index after its last quote. */
    private function quotedKey(int $end, bool $spaced, string $sign): ?Key
    {
        $bytes = $this->bytes;
        $byte = $bytes->at($end - 1);
        $slashes = $this->back($end - 1, '\\');
        $nameEnd = $end - 1 - $slashes;
        $length = $bytes->back(max($this->floor, $nameEnd - self::MAX_SHORT), $nameEnd, self::QUOTES . "\\\r\n", true);
        $start = $nameEnd - $length;
        if ($length === 0 || $start <= $this->floor || $bytes->at($start - 1) !== $byte || $this->back($start - 1, '\\') !== $slashes) {
            return null;
        }
        $name = $bytes->part($start, $nameEnd);
        // Json::keys() knows the parent of a key such as "code", and the fields
        // of "session". It reads only the keys in double quotes before a colon.
        $isJson = $end <= $this->jsonEnd && $byte === '"' && $sign === ':';
        if ($isJson && in_array($this->rules->rule($name, ''), [Secret::Common, Secret::NotObject], true)) {
            return null;
        }
        $secret = $this->rules->textRule($name);
        if (in_array($secret, [Secret::No, Secret::Random], true) && ! $isJson && ! $this->rules->isInput && Keys::isCode($name) && $this->isOauth()) {
            $secret = $this->rules->ofInput()->textRule($name);
        }

        return $secret === Secret::No ? null : new Key($name, $secret, str_repeat('\\', $slashes) . $byte, $spaced);
    }

    /**
     * Reads the columns of a database error: "Key (user_id, token)=(5, x)". The
     * key is sensitive when one of the columns is sensitive.
     */
    private function column(int $end): ?Key
    {
        $length = $this->bytes->back(max($this->floor, $end - self::MAX_SHORT), $end, '()', true);
        if ($this->bytes->at($end - $length - 1) !== '(') {
            return null;
        }
        foreach (explode(',', $this->bytes->part($end - $length, $end)) as $name) {
            $name = trim(trim($name), '"');
            if ($this->rules->textRule($name) === Secret::Yes) {
                return new Key($name, Secret::Yes);
            }
        }

        return null;
    }

    /**
     * Filters the value that starts at or after the index. It returns the end of
     * the value, or null when the value stays.
     */
    private function value(Key $key, string $sign, int $at): ?int
    {
        $bytes = $this->bytes;
        if ($sign === '=' && $bytes->at($at) === '=' && self::quoteAt($bytes, $at + 1) !== null) {
            // token=="x"
            $at++;
        }
        $line = $bytes->run($at, " \t");
        $prose = $key->quote === null && ($sign === ':' || $sign === '=>');
        $space = $prose ? $line : $bytes->run($at, Source::SPACE);
        $quote = self::quoteAt($bytes, $at + $space);
        if ($quote !== null) {
            // "code: 'E1'" is prose, and "code = 'x'" is not.
            $common = $sign === '=' || ($sign === ':' && $key->quote !== null);
            if (($key->secret === Secret::Common && ! $common) || ($prose && $this->isParserError($key, $at))) {
                return null;
            }
            $start = $at + $space + strlen($quote);
            if ($key->quote === null && $this->closes($at + $space, $quote)) {
                return null;
            }
            $end = self::valueEnd($bytes, $start, $quote);
            if ($this->isPlain($start, $end, $quote) || ($sign === '=>' && $this->isFieldRule($start, $end))) {
                return null;
            }

            return $this->replace($start, $this->nestedEnd($start, $end, $quote));
        }
        if ($sign === ':' || $sign === '=>') {
            if ($key->secret === Secret::Common) {
                return null;
            }
            $at += $space;
            if ($key->quote !== null) {
                return $this->jsonValue($key, $key->quote, $at);
            }
            if ($sign === ':') {
                return $this->prose($key, $at);
            }
            // print_r() of PHP: "[password] => hunter@db.test".
            $end = Keys::isPassword($key->name) ? $this->loginEnd($key, $at, $this->bareEnd($at, false)) : null;

            return $end === null ? null : $this->replace($at, $end);
        }
        // In "password= user=ana", the password is empty.
        if (($sign === '=' && ! $key->spaced && $line > 0) || $line < $space || ($key->secret === Secret::Common && ($sign !== '=' || $key->spaced))) {
            return null;
        }

        return $this->assigned($key, $at + $line);
    }

    /**
     * The end of a value, before a key that is in the value. In
     * "password": "{"token": "x"}", the value has JSON text with no escapes. Its first
     * quotes are the quotes of a key, so the scan must read this key.
     */
    private function nestedEnd(int $start, int $end, string $quote): int
    {
        if ($this->bytes->at($this->bytes->skipSpace($end + strlen($quote))) !== ':') {
            return $end;
        }
        $value = $this->bytes->part($start, $end);
        $key = str_contains($value, '{') ? strrpos($value, $quote) : false;

        return $key === false || $key === 0 ? $end : $start + $key;
    }

    /** True for 'password' => 'required|min:8' in the source lines of a frame. */
    private function isFieldRule(int $start, int $end): bool
    {
        return $end - $start < self::MAX_SHORT && preg_match(self::FIELD_RULES, $this->bytes->part($start, $end)) === 1;
    }

    /**
     * True for an empty text and for true, false or null in quotes. When more
     * text touches the last quote, the value is not clear: ''x''.
     */
    private function isPlain(int $start, int $end, string $quote): bool
    {
        $bytes = $this->bytes;
        // In SQL, '' starts a text or is an empty text. valueEnd() reads it as a
        // quote in a text.
        if ($quote === "'" && $bytes->at($start) === "'") {
            $end = $start;
        }
        if ($end >= $bytes->length || $end - $start > 5 || ! self::isPlainText($bytes->part($start, $end))) {
            return false;
        }
        $after = $end + strlen($quote);
        $space = $bytes->run($after, Source::SPACE);
        $byte = $bytes->at($after + $space);

        return $byte === '' || str_contains(',;)]}&<>', $byte) || ($space > 0 && ! str_contains("\"'`\\+.|", $byte));
    }

    /**
     * True when the quote after a sign ends the text around the key, so the value
     * is empty: url="https://a.test/?token=" password="x". If the scan reads it as
     * the start of a value, the value goes to the start of the next one, and the
     * next secret stays.
     */
    private function closes(int $at, string $quote): bool
    {
        $bytes = $this->bytes;
        $start = $at + strlen($quote);
        $byte = $bytes->at($start);
        if ($byte !== '' && ! str_contains(Source::SPACE . ",;:.&()[]{}<>/?|+\"'`", $byte)) {
            return false;
        }
        $end = self::findQuote($bytes, $start, $quote, true);
        if ($end === $start && $end < $bytes->length) {
            // password="" has an empty value.
            return false;
        }
        $isInside = $this->isInside($at, $quote);
        if ($end >= $bytes->length) {
            return $isInside;
        }
        if ($bytes->run($end, '\\') !== strlen($quote) - 1) {
            // This quote ends the text around both quotes.
            return $isInside && preg_match('~[A-Za-z0-9\x80-\xFF]~', $bytes->part($start, $end)) !== 1;
        }
        // The next quote starts a text when a sign or a space is before it.
        $opens = str_contains(Source::SPACE . '=:({[,', $bytes->at($end - 1));
        $after = $bytes->at($end + strlen($quote));

        return $isInside
            ? $opens || Ascii::isAlnum($after)
            : $opens && $after !== '' && ! str_contains(Source::SPACE . ',;)]}', $after);
    }

    /** True when the last quote of the same form before the index starts a text. */
    private function isInside(int $at, string $quote): bool
    {
        $end = $at;
        while (($index = $this->bytes->findBack($this->floor, $end, $quote[-1])) !== null) {
            $slashes = $this->back($index, '\\');
            $start = $index - $slashes;
            if ($slashes === strlen($quote) - 1) {
                // The quote at the floor ends the value that the scan filtered.
                if ($this->floor > 0 && $start === $this->floor) {
                    return false;
                }

                return $start === 0 || str_contains(Source::SPACE . '=:({[,<>', $this->bytes->at($start - 1));
            }
            $end = $start;
        }

        return false;
    }

    /** "Unexpected token: '}'" tells about the text that a parser reads. */
    private function isParserError(Key $key, int $at): bool
    {
        return strcasecmp($key->name, 'token') === 0
            && str_ends_with(strtolower($this->bytes->part(max(0, $at - 17), $at)), 'expected token:');
    }

    /**
     * The value after a key in quotes and ":". A word with no quotes, such as
     * null or active, tells nothing about a secret.
     */
    private function jsonValue(Key $key, string $quote, int $at): ?int
    {
        if ($this->isBlock($at)) {
            $end = self::blockEnd($this->bytes, $at);

            return self::isPlainValue($this->bytes->part($at, $end)) ? null : $this->replace($at, $end, $quote);
        }
        $end = $at + $this->bytes->runTo($at, Source::SPACE . self::QUOTES . ',}]\\');
        $value = $this->bytes->part($at, $end);

        return strpbrk($value, '0123456789') !== false && ! self::stays($key->name, $value) ? $this->replace($at, $end, $quote) : null;
    }

    /** The value after "=". */
    private function assigned(Key $key, int $at): ?int
    {
        $bytes = $this->bytes;
        if ($bytes->at($at) === '(') {
            $last = $at + 1 + self::MAX_SHORT * 4;
            $end = $bytes->find(min(max($this->noClose, $at + 1), $last), $last, ')');
            if ($end === null) {
                $this->noClose = $last;
            } elseif ($end > $at + 1) {
                $cut = $this->cutEnd($key, $end);
                if ($cut !== null) {
                    return $this->replace($at, $cut);
                }

                return $bytes->part($at + 1, $end) === Scrubber::FILTERED ? null : $this->replace($at + 1, $end);
            }
        }
        if ($key->secret === Secret::Yes && $this->isBlock($at)) {
            $end = self::blockEnd($bytes, $at);
        } else {
            $parameter = $key->before !== '' && str_contains('?&;', $key->before);
            $end = $this->bareEnd($at, $parameter);
            // "authorization=Basic x"
            $next = $end + $bytes->run($end, ' ');
            if ($next > $end && in_array(strtolower($bytes->part($at, $end)), self::SCHEMES, true)) {
                $last = $this->bareEnd($next, $parameter);
                $end = $this->isToken($next, $last) ? $last : $end;
            }
        }
        $value = $bytes->part($at, $end);
        if (str_starts_with($value, Scrubber::FILTERED . '@') && $this->isHost($at + strlen(Scrubber::FILTERED) + 1)) {
            // "password=[Filtered]@db.test"
            return $at + strlen(Scrubber::FILTERED);
        }
        // "password=&user=ana@example.com"
        $hasNone = $value === '' ? in_array($bytes->at($at), ['', '&'], true) : Ascii::isLetters($value) && self::stays($key->name, $value);
        $cut = $hasNone ? null : $this->cutEnd($key, $end);
        if ($cut !== null) {
            return $this->replace($at, $cut);
        }
        if ($value === Scrubber::FILTERED) {
            return $end;
        }

        return $end === $at || self::stays($key->name, $value) ? null : $this->replace($at, $end);
    }

    /**
     * The value after a key with no quotes and ":". The text is often prose, for
     * example "password: Required". So the key must end with a strong word, and the
     * value must have 6 or more characters with a letter and a digit. A token
     * must have 16, because a parser writes "unexpected token: name1".
     */
    private function prose(Key $key, int $at): ?int
    {
        $bytes = $this->bytes;
        if ($this->isBlock($at)) {
            // "session: { id: 5 }" tells about a session, and
            // "token: { value: "x" }" has a value.
            $open = $at + 1 + min(64, $bytes->run($at + 1, Source::SPACE));
            $name = $bytes->run($open, self::ALNUM . '_$-');
            $colon = $open + $name;
            $value = $colon + ($bytes->at($colon + 1) === ' ' ? 2 : 1);
            $isText = self::quoteAt($bytes, $open) !== null
                || ($name >= 1 && $name <= 64 && $bytes->at($colon) === ':' && self::quoteAt($bytes, $value) !== null);

            return $isText ? $this->replace($at, self::blockEnd($bytes, $at)) : null;
        }
        $header = $this->header($key->name, $at);
        if ($header !== null) {
            return $this->replace($header[0], $this->cutEnd($key, $header[1]) ?? $header[1]);
        }
        // The port of a host: "http://my-secret:8200/v1". But "/prod/db/password: x" is a setting.
        $isPort = ($key->before === '/' || $key->before === '@') && preg_match('~^:[0-9]{1,5}(?!\w)~', $bytes->part($at - 1, $at + 6)) === 1;
        if ($isPort || $at < $this->clear) {
            return null;
        }
        $isStrong = $this->rules->isStrong($key->name);
        if (! $isStrong && ! (Keys::isPassword($key->name) && $this->lastAt($at) !== null)) {
            return null;
        }
        $end = $this->bareEnd($at, false);
        $login = $this->loginEnd($key, $at, $end);
        if ($login !== null) {
            return $this->replace($at, $login);
        }
        if (! $isStrong) {
            return null;
        }
        $value = $bytes->part($at, $end);
        $isSecret = strlen($value) >= (str_ends_with(strtolower($key->name), 'token') ? 16 : 6)
            && strpbrk($value, '0123456789') !== false && preg_match('~[A-Za-z]~', $value) === 1;
        if (! $isSecret && strlen($value) >= 16) {
            // No end of this value has a digit and a letter.
            $this->clear = $end;
        }
        // A value with [Filtered] has no other secret, for example
        // "token: password=[Filtered]".
        $filtered = strrpos($value, Scrubber::FILTERED);
        if ($filtered !== false) {
            $this->clear = max($this->clear, $at + $filtered + 1);

            return null;
        }

        return $isSecret && ! self::stays($key->name, $value) ? $this->replace($at, $end) : null;
    }

    /**
     * The end of the value of a login after ":" or "=>": "passwd: hunter@db.test".
     * The value that goes to $end can be a part of it.
     */
    private function loginEnd(Key $key, int $at, int $end): ?int
    {
        $value = $this->bytes->part($at, $end);
        if ($value !== Scrubber::FILTERED && ($value === '' || Ascii::isLetters($value)) && self::stays($key->name, $value)) {
            return null;
        }
        $cut = $this->cutEnd($key, $end);
        if ($cut !== null) {
            return $cut;
        }
        $last = $this->lastAt($at);
        if ($last === null || $last >= $end || str_contains($value, Scrubber::FILTERED)) {
            return null;
        }

        return $this->isHost($last + 1) && strpbrk($value, '0123456789') === false ? $last : $end;
    }

    /**
     * The end of a password that has more text after $end:
     * "passwd: a,b=c@db.test". A password can have a "," or an "&", so it goes to
     * the last "@" before white space. The host stays. If no host comes after the
     * "@", the "@" is a part of the password.
     */
    private function cutEnd(Key $key, int $end): ?int
    {
        // A token has no "&", and the next parameter can have an "@": "token=x&email=ana@b.test".
        if ($key->secret !== Secret::Yes || ($this->bytes->at($end) === '&' && ! Keys::isPassword($key->name))) {
            return null;
        }
        $last = $this->lastAt($end);

        return $last === null ? null : ($this->isHost($last + 1) ? $last : $this->bareEnd($last + 1, false));
    }

    /** The index of the last "@" in the text at the index that has no white space. */
    private function lastAt(int $at): ?int
    {
        [$start, $end, $last] = $this->lastRun;
        if ($at >= $start && $at < $end) {
            return $last !== null && $last >= $at ? $last : null;
        }
        $text = $this->bytes->text;
        $length = $this->bytes->length;
        $last = null;
        $index = $at;
        while ($index < $length) {
            $index += strcspn($text, '<@' . self::QUOTES . Source::SPACE, $index);
            $byte = $text[$index] ?? ' ';
            if ($byte === '@') {
                $last = $index;
            } elseif ($byte === '<' ? ($text[$index + 1] ?? '') === '/' : ! self::isQuote($byte) || ! $this->hasMore($index)) {
                // White space, the end of a tag: <a>password=abc</a><b>ana@b.test</b>,
                // or the end of a string: "password=abc","ana@b.test".
                break;
            }
            $index++;
        }
        $this->bytes->count(max(0, $index - $at));
        $this->lastRun = [$at, $index, $last];

        return $last;
    }

    /** True for the name or the number of a host. A capital is a part of a password: "@jUh.RMs". */
    private function isHost(int $at): bool
    {
        $host = substr($this->bytes->text, $at, strspn($this->bytes->text, self::LOWER . '0123456789.-', min($at, $this->bytes->length), 253));
        $after = $this->bytes->at($at + strlen($host));

        // "@db.test|x" is a part of a password.
        return ($after === '' || str_contains(Source::SPACE . self::QUOTES . ':/?#&,;)]}>\\', $after)) && Logins::isHost(rtrim($host, '.'));
    }

    /**
     * The secret of a header with a login, a cookie or a key. A value with no
     * digit and fewer than 16 characters is prose, for example
     * "Authorization: missing".
     *
     * @return array{int, int}|null
     */
    private function header(string $name, int $at): ?array
    {
        // The names come first, so that the scan does not read a value in vain.
        if (preg_match('~(cookies?)$|(x-api-key|x_api_key)$|authorization$~iD', $name, $match) !== 1 || $at < $this->headerClear) {
            return null;
        }
        $isKey = isset($match[2]);
        $bytes = $this->bytes;
        $wordStops = Source::SPACE . self::QUOTES . ',;';
        $end = $at + $bytes->runTo($at, $wordStops);
        $filtered = strrpos($bytes->part($at, $end), Scrubber::FILTERED);
        if ($filtered !== false) {
            $this->headerClear = $at + $filtered + 1;

            return null;
        }
        if (! $isKey && isset($match[1])) {
            $last = $end;
            while ($bytes->at($last) === ';') {
                $pair = $last + 1 + $bytes->run($last + 1, ' ');
                $pairEnd = $pair + $bytes->runTo($pair, $wordStops);
                if (! str_contains($bytes->part($pair, $pairEnd), '=')) {
                    break;
                }
                $last = $pairEnd;
            }

            return $last > $end || str_contains($bytes->part($at, $end), '=') || $this->isToken($at, $last) ? [$at, $last] : null;
        }
        $scheme = $isKey ? '' : strtolower($bytes->part($at, $end));
        $next = $end + ($isKey ? 0 : $bytes->run($end, " \t"));
        if (in_array($scheme, self::SCHEMES, true)) {
            $end = $next + $bytes->runTo($next, $wordStops);

            return $this->isToken($next, $end) ? [$next, $end] : null;
        }
        if (in_array($scheme, ['digest', 'hawk', 'oauth', 'signature', 'aws4-hmac-sha256'], true)) {
            // The first parameter comes soon, so the scan reads the full line only
            // when it filters the line.
            $last = $next + self::MAX_SHORT * 4;
            $sign = $bytes->find(min(max($this->noEqual, $next), $last), $last, "=\r\n");
            if ($sign === null) {
                $this->noEqual = $last;

                return null;
            }

            return $bytes->at($sign) === '=' ? [$next, $next + $bytes->runTo($next, "\r\n")] : null;
        }

        return $this->isToken($at, $end) ? [$at, $end] : null;
    }

    /** True for a value of a header that is not a word. */
    private function isToken(int $start, int $end): bool
    {
        $value = $this->bytes->part($start, $end);

        return ! str_contains($value, Scrubber::FILTERED) && (strlen($value) >= 16 || strpbrk($value, '0123456789') !== false);
    }

    /**
     * The end of a value with no quotes. A mark such as "," or ")" is a part of the
     * value only before more text, and "&", "," or ";" is not a part of it before
     * the next "key=".
     */
    private function bareEnd(int $start, bool $parameter): int
    {
        $text = $this->bytes->text;
        $length = $this->bytes->length;
        $index = $start;
        while ($index < $length) {
            $index += strcspn($text, self::BARE_STOPS, $index);
            if ($index >= $length) {
                break;
            }
            $byte = $text[$index];
            if ($byte === '[' && $this->isFiltered($index)) {
                $index += strlen(Scrubber::FILTERED);

                continue;
            }
            if ($byte === '\\') {
                $next = $index + $this->bytes->run($index, '\\');
                if (self::isSpace($this->bytes->at($next)) || self::isQuote($this->bytes->at($next))) {
                    break;
                }
                $index = $next;

                continue;
            }
            if ($byte === '<' || $byte === '>' || self::isSpace($byte) || ! $this->hasMore($index)
                || ($byte === '&' && $parameter) || (str_contains('&,;', $byte) && $this->isNextKey($index + 1))) {
                break;
            }
            $index++;
        }
        $this->bytes->count(max(0, $index - $start));

        return $index;
    }

    /** True when a value can go on after the mark at this index. */
    private function hasMore(int $index): bool
    {
        $byte = $this->bytes->at($index + 1);

        return $byte !== '' && str_contains(self::MORE, $byte);
    }

    /** True when a key and "=" start at this index. */
    private function isNextKey(int $index): bool
    {
        $name = $index < $this->bytes->length ? strspn($this->bytes->text, self::NAME, $index, 65) : 0;

        return $name >= 1 && $name <= 64 && $this->bytes->at($index + $name) === '=';
    }

    /** True for the start of an object or of a list, and not of [Filtered]. */
    private function isBlock(int $at): bool
    {
        $byte = $this->bytes->at($at);

        return ($byte === '{' || $byte === '[') && ! $this->isFiltered($at);
    }

    private function isFiltered(int $at): bool
    {
        return substr_compare($this->bytes->text, Scrubber::FILTERED, $at, strlen(Scrubber::FILTERED)) === 0;
    }

    /**
     * The end of the value, or of a secret that starts in it and ends after it. In
     * password=\"secret="x", the first value has no end, and the quote that ends
     * it starts the next secret.
     */
    private function lastEnd(int $start, int $end): int
    {
        $bytes = $this->bytes;
        $index = $start;
        while ($index <= $end) {
            $at = $bytes->find($index, $end + 2, ':=');
            if ($at === null) {
                break;
            }
            // A sign after the value is a part of it only in user[token]=x and in
            // "token": "x".
            $mark = $bytes->at($end);
            if ($at > $end + 1 || ($at === $end + 1 && $mark !== ']' && ! self::isQuote($mark))) {
                break;
            }
            $sign = $bytes->at($at) === ':' ? ':' : ($bytes->at($at + 1) === '>' ? '=>' : '=');
            $index = $at + strlen($sign);
            $value = $index + $bytes->run($index, ' ');
            if ($value > $end + 3) {
                break;
            }
            $quote = self::quoteAt($bytes, $value);
            if (($quote === null && $at < $end) || $this->key($at, $sign)?->secret !== Secret::Yes) {
                continue;
            }
            if ($quote === null) {
                $end = $sign === '=' ? max($end, $this->bareEnd($index, false)) : $end;

                continue;
            }
            if ($this->closes($value, $quote)) {
                continue;
            }
            $last = self::findQuote($bytes, $value + strlen($quote), $quote, false);
            if ($last === $bytes->length && $value < $end) {
                $last = self::findQuote($bytes, $value + strlen($quote), $quote, true);
                if ($last === $bytes->length) {
                    // Not the start of a string, for example the quote in "don't".
                    continue;
                }
            }
            $end = max($end, $last);
        }

        return $end;
    }

    /**
     * Puts [Filtered] in place of the value. The quote goes around it, so that
     * JSON text stays JSON text.
     */
    private function replace(int $start, int $end, string $quote = ''): int
    {
        $end = $this->lastEnd($start, $end);
        // After the limit, scan() filters the rest of the text.
        if (! $this->bytes->isOver() && ($quote !== '' || $this->bytes->part($start, $end) !== Scrubber::FILTERED)) {
            $this->edits->replace($start, $end, $quote . Scrubber::FILTERED . $quote);
        }

        return $end;
    }

    /** True for a value that is never a secret: a plain text, an empty list and an empty object. */
    public static function isPlainValue(string $value): bool
    {
        return self::isPlainText($value) || preg_match('~^(?:\{\s*+\}|\[\s*+\])$~D', $value) === 1;
    }

    /** True for an empty text and for the text "true", "false" or "null". */
    public static function isPlainText(string $text): bool
    {
        return $text === '' || (strlen($text) < 6 && in_array(strtolower($text), ['true', 'false', 'null'], true));
    }

    /**
     * True for a value with no quotes that tells nothing: an empty value, a
     * placeholder of a query or of a template, and a number of tokens.
     */
    public static function stays(string $key, string $value): bool
    {
        // ":name" is a parameter in SQL, and ":s3cretPass" is a password.
        return $value === Scrubber::FILTERED
            || preg_match('~^(?:(?:none|null|nil|undefined|true|false|\?)\.?|:(?-i:[a-z_]+)|%[a-z0-9_.]|\{(?:[0-9]{1,2}|[a-z_.]+)\}|\$[0-9]{1,2})$~iD', $value) === 1
            || (Ascii::isDigits($value) && preg_match('~(?:tokens|counts)$~iD', $key) === 1);
    }

    /**
     * The index of the quote that ends the string. The quote has the same number of
     * backslashes as the quote at the start, and a quote in the string has more. A
     * quote with fewer ends the string around this one. A string with no end goes
     * to the end of the text.
     *
     * @param  bool  $twoEnd  '' also ends the string: it is often the end of one string and the start of the next one.
     *
     * @phpstan-impure
     */
    private static function findQuote(Source $bytes, int $start, string $quote, bool $twoEnd): int
    {
        $length = $bytes->length;
        if ($bytes->isOver()) {
            return $length;
        }
        $byte = $quote[-1];
        $size = strlen($quote);
        $index = $start;
        $end = $length;
        while ($index < $length) {
            $index += strcspn($bytes->text, '\\' . $byte, $index, $length - $index);
            $slashes = $bytes->run($index, '\\');
            $at = $index + $slashes;
            if ($bytes->at($at) === $byte) {
                // SQL writes a quote in a string two times.
                if ($slashes === 0 && $quote === "'" && ! $twoEnd && $bytes->at($at + 1) === "'") {
                    $index = $at + 2;

                    continue;
                }
                // A command line writes a quote in a part as '\'' or as '"'"'.
                if ($slashes === 0 && $quote === "'" && ! $twoEnd && preg_match('~\G\'(?:\\\\\'|"\'")\'~', $bytes->text, $match, 0, $at) === 1) {
                    $index = $at + strlen($match[0]);

                    continue;
                }
                if ($slashes % (2 * $size) < $size) {
                    $end = $at - min($size - 1, $slashes);
                    break;
                }
            }
            $index = $at + 1;
        }
        $bytes->count(max(0, $end - $start));

        return $end;
    }

    /**
     * The end of a secret in quotes. In 'it's x', a letter comes after the second
     * quote, so that quote does not end the secret. The search for the next quote
     * ends at '', because password='a'b can be there again and again.
     */
    private static function valueEnd(Source $bytes, int $start, string $quote): int
    {
        $size = strlen($quote);
        $end = self::findQuote($bytes, $start, $quote, false);
        $slashes = $bytes->run($end, '\\');
        if ($slashes < $size - 1 && Ascii::isAlnum($bytes->at($end + $slashes + 1))) {
            // In \"hun"ter2\", the second quote is a part of the secret.
            $end = self::findQuote($bytes, $end + $slashes + 1, $quote, true);
        }
        while (Ascii::isAlnum($bytes->at($end + $size)) && $bytes->run($end, '\\') === $size - 1) {
            $next = self::findQuote($bytes, $end + $size, $quote, true);
            if ($next >= $bytes->length || ($quote === "'" && $bytes->at($next + 1) === "'")) {
                break;
            }
            $end = $next;
        }

        return $end;
    }

    /** The index after the string that starts with a quote, or with a quote and the backslashes before it. */
    public static function quoteEnd(Source $bytes, int $start): int
    {
        $quote = self::quoteAt($bytes, $start);
        if ($quote === null) {
            return $start + 1;
        }
        $first = $start + strlen($quote);
        $end = self::valueEnd($bytes, $first, $quote);
        if (in_array($bytes->at($first), ['{', '['], true)) {
            // \"{"a":"x"}\": the quotes in the value have no backslash.
            $end = max($end, self::blockEnd($bytes, $first));
        }

        return min($bytes->length, $end + strlen($quote));
    }

    /** The index after the object or the list. A block with no end goes to the end of the text. */
    private static function blockEnd(Source $bytes, int $start): int
    {
        $depth = 0;
        $index = $start;
        while ($index < $bytes->length) {
            $index += strcspn($bytes->text, '{}[]\\' . self::QUOTES, $index, $bytes->length - $index);
            $byte = $bytes->at($index);
            if ($byte === '') {
                break;
            }
            if ($byte === '{' || $byte === '[') {
                $depth++;
            } elseif ($byte === '}' || $byte === ']') {
                $depth = max(0, $depth - 1);
                if ($depth === 0) {
                    $bytes->count($index - $start);

                    return $index + 1;
                }
            } else {
                $quote = self::quoteAt($bytes, $index);
                $index += $quote === null
                    ? $bytes->run($index, '\\')
                    : self::findQuote($bytes, $index + strlen($quote), $quote, false) + strlen($quote) - $index;

                continue;
            }
            $index++;
        }
        $bytes->count($bytes->length - min($start, $bytes->length));

        return $bytes->length;
    }

    /** Filters the text of an XML element with a strong name: <password>x</password>. */
    public static function tags(string $text, Rules $rules): string
    {
        $bytes = new Source($text);
        $edits = new Edits($text);
        $index = 0;
        while (($found = $bytes->find($index, $bytes->length, '<')) !== null) {
            $start = $found + 1;
            $nameEnd = $start + $bytes->run($start, self::NAME . ':');
            $tagEnd = $nameEnd + $bytes->runTo($nameEnd, '<>');
            $value = $tagEnd + 1;
            if ($bytes->isOver()) {
                break;
            }
            if ($nameEnd === $start || $bytes->at($tagEnd) !== '>') {
                $index = $tagEnd;

                continue;
            }
            $end = $value + $bytes->runTo($value, '<');
            if ($bytes->isOver()) {
                break;
            }
            $index = $end;
            $inner = $bytes->part($value, $end);
            if ($inner === '' || $inner === Scrubber::FILTERED) {
                continue;
            }
            $name = $bytes->part($start, $nameEnd);
            $close = '</' . $name;
            if (substr_compare($text, $close, min($end, $bytes->length), strlen($close)) === 0
                && preg_match('~\G[>\s]~', $text, $match, 0, $end + strlen($close)) === 1
                && $rules->hasStrong($name) && $rules->isSecretPair($name, $inner)) {
                $edits->replace($value, $end, Scrubber::FILTERED);
            }
        }
        if ($bytes->isOver()) {
            // The rule did not read the text after this index.
            $edits->replace($index, $bytes->length, Scrubber::FILTERED);
        }

        return $edits->finish();
    }

    /** "--key x" and "--code x" are usual options. "--clave x" is a password. */
    private static function isSecretOption(string $name, Secret $secret): bool
    {
        return $secret !== Secret::No && ($secret !== Secret::Common || preg_match('~clave]?$~iD', $name) === 1);
    }

    /**
     * Filters the value of a command option with a sensitive name: "--password x".
     * The rule for key=value reads "--password=x". A text about an option stays,
     * for example "The --token option is required".
     */
    public static function options(string $text, Rules $rules): string
    {
        $bytes = new Source($text);
        $edits = new Edits($text);
        $index = 0;
        while (($found = strpos($text, '--', $index)) !== false) {
            $bytes->count($found - $index);
            $start = $found + 2;
            $nameEnd = $start + $bytes->run($start, self::NAME . ':');
            if ($bytes->isOver()) {
                break;
            }
            $index = $nameEnd;
            $name = $bytes->part($start, $index);
            // The byte before the option, or before its quote.
            $before = $bytes->at($start - 3);
            $quote = $before === '"' || $before === "'" ? $before : '';
            if (($before !== '' && $quote === '' && str_contains(self::NAME, $before)) || $name === '' || str_contains('.:', $name[-1])
                || ! self::isSecretOption($name, $rules->textRule($name))) {
                continue;
            }
            if ($quote !== '' && $bytes->at($index) === '=') {
                // '--password=a b'
                $end = self::findQuote($bytes, $index + 1, $quote, false);
                if ($bytes->isOver()) {
                    break;
                }
                $value = $bytes->part($index + 1, $end);
                if ($value !== '' && $value !== Scrubber::FILTERED && $rules->isSecretPair($name, $value)) {
                    $edits->replace($index + 1, $end, Scrubber::FILTERED);
                }
                $index = $end;

                continue;
            }
            $from = $index + ($quote !== '' && $bytes->at($index) === $quote ? 1 : 0);
            // "--password=>x" also has a value.
            $sign = $bytes->part($from, $from + 2) === '=>' ? 2 : 0;
            $space = $sign + $bytes->run($from + $sign, Source::SPACE);
            $at = $from + $space;
            if ($space === 0 || $bytes->at($at) === '-') {
                continue;
            }
            $open = self::quoteAt($bytes, $at);
            $value = $at + strlen((string) $open);
            $end = $open === null ? $at + $bytes->runTo($at, Source::SPACE) : self::findQuote($bytes, $value, $open, false);
            if ($bytes->isOver()) {
                break;
            }
            $word = $bytes->part($value, $end);
            if ($rules->isSource && (($open !== null && $from > $index) || ! Ascii::isAlnum($word[0] ?? ''))) {
                // The next argument of a call.
                continue;
            }
            if ($word !== '' && $word !== Scrubber::FILTERED && ($open !== null || preg_match(self::PROSE, $word) !== 1) && $rules->isSecretPair($name, $word)) {
                $edits->replace($value, $end, Scrubber::FILTERED);
                $index = $end;
            }
        }
        if ($bytes->isOver()) {
            // The rule did not read the text after this index.
            $edits->replace($index, $bytes->length, Scrubber::FILTERED);
        }

        return $edits->finish();
    }
}
