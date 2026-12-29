<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

use ArrayObject;
use Closure;
use Mothtrap\Scrubber;
use stdClass;
use Throwable;

/**
 * The rules of the app for one place of an event. A place is the data that the
 * app writes, or the input of a request.
 *
 * @internal
 */
final class Rules
{
    /** A body that is one URL. */
    private const ONLY_URL = '~^\s*+[a-z][a-z0-9+.\-]*+://\S++\s*+$~iD';

    /** A pair of JSON text and an XML element that have no secret after the rules. */
    private const CLEAN_PAIR = '~(["\'])[^"\'\\\\]*+\1\s*+:\s*+["\']?\[Filtered\]["\']?~';

    private const CLEAN_TAG = '~<[\w:.\-]++(?:\s[^<>]*+)?>\[Filtered\]</[\w:.\-]++\s*+>~';

    private const ATTRIBUTES = '~<[\w:.\-]++\s[^<>]*+~';

    /** The key that is next to "code" in the answer of an OAuth server. */
    public const STATE = 'state';

    /** The parameters that come with the "code" of an OAuth request. */
    private const OAUTH_NAMES = ['grant_type', 'redirect_uri', 'code_verifier'];

    /** The headers that hold a login or a cookie. */
    private const SECRET_HEADERS = ['authorization', 'proxy-authorization', 'cookie', 'set-cookie'];

    /** The headers that hold a URL. */
    private const URL_HEADERS = ['referer', 'origin'];

    /** No known form of a secret is shorter. */
    private const SHORTEST_SECRET = 8;

    private const MAX_CACHED_KEYS = 1000;

    /** The cache does not keep a longer key. */
    private const MAX_CACHED_LENGTH = 100;

    /** The value is in an answer or in an error, for example in "response". There, "code" is the cause. */
    private bool $inAnswer = false;

    /** The value is in an object such as "session", at each depth. */
    private bool $inSession = false;

    /** The value is in the data of the user. The app gives it on purpose. */
    public bool $ofUser = false;

    /** The value is a parameter, a header or a part of a body. */
    public bool $isInput = false;

    /** The text is a line of the source code of the app. */
    public bool $isSource = false;

    /**
     * The rule for each key. All the copies of an object have the same cache.
     *
     * @var ArrayObject<string, Secret>
     */
    private readonly ArrayObject $cache;

    /**
     * @param  list<string>  $words  The words of the app, in the form of Keys::normal().
     * @param  array<string, true>  $allowed  The names of scrub_allow, in the form of Keys::exact().
     */
    public function __construct(private readonly array $words = [], private readonly array $allowed = [])
    {
        /** @var ArrayObject<string, Secret> $cache */
        $cache = new ArrayObject();
        $this->cache = $cache;
    }

    /** The same rules for the input of a request. */
    public function ofInput(): self
    {
        $rules = clone $this;
        $rules->isInput = true;

        return $rules;
    }

    /** The same rules for the user: a phone number with "+" is not a card number. */
    public function ofUser(): self
    {
        $rules = clone $this;
        $rules->ofUser = true;

        return $rules;
    }

    /** The rules for a line of source code. There, the value of a key is most times code. Only a text is a secret. */
    public function ofSource(): self
    {
        $rules = clone $this;
        $rules->isSource = true;
        // In a query in a source line, "code" is a code of one use.
        $rules->isInput = true;

        return $rules;
    }

    /** The rules for the value of the object with this name. */
    public function under(string $name): self
    {
        $inAnswer = Keys::answers($name) ?? $this->inAnswer;
        $inSession = $this->inSession || Keys::holder($name) !== null;
        if ($inAnswer === $this->inAnswer && $inSession === $this->inSession) {
            return $this;
        }
        $rules = clone $this;
        $rules->inAnswer = $inAnswer;
        $rules->inSession = $inSession;

        return $rules;
    }

    /**
     * The rule for a key. A word of the app wins over the allow list, and the
     * allow list wins over the default rules.
     *
     * @param  string  $parent  The key of the object that has this key, or an empty text.
     */
    public function rule(string $key, string $parent): Secret
    {
        if (strlen($key) + strlen($parent) > self::MAX_CACHED_LENGTH) {
            return $this->findRule($key, $parent);
        }
        $name = ($this->isInput ? '1' : '0') . ($this->inSession ? '1' : '0') . ($this->inAnswer ? '1' : '0') . $parent . "\0" . $key;
        $rule = $this->cache[$name] ?? null;
        if ($rule === null) {
            if (count($this->cache) >= self::MAX_CACHED_KEYS) {
                $this->cache->exchangeArray([]);
            }
            $this->cache[$name] = $rule = $this->findRule($key, $parent);
        }

        return $rule;
    }

    private function findRule(string $key, string $parent): Secret
    {
        if ($this->hasProjectWord($key)) {
            return Secret::Yes;
        }
        $rule = $this->inSession && Keys::isSessionSecret($key) ? Secret::Yes : Keys::rule($key, $parent, $this->isInput);
        if ($rule === Secret::No && $this->inSession && ! Keys::isId($key)) {
            $rule = Secret::Random;
        }

        return $rule === Secret::No || ($rule === Secret::Unclear && $this->inAnswer && Keys::isCode($key)) || isset($this->allowed[Keys::exact($key)])
            ? Secret::No
            : $rule;
    }

    /** The rule for a key in a text. The rules do not look at the fields of an object that is not JSON. */
    public function textRule(string $key): Secret
    {
        $rule = $this->rule($key, '');

        return $rule === Secret::NotObject ? Secret::Yes : $rule;
    }

    public function isSecretPair(string $key, string $value): bool
    {
        $rule = $this->rule($key, '');

        return match ($rule) {
            Secret::Unclear => (new Facts($key, ''))->isSecretText($value),
            Secret::Random => Facts::isRandomField($key, $value),
            default => $rule !== Secret::No,
        };
    }

    /** True when the key has a word of the app. Such a key has no value that stays. */
    public function hasProjectWord(string $key): bool
    {
        return Keys::hasWord($key, $this->words);
    }

    /** True when the key ends with a word such as "password", or with a word of the app. */
    public function isStrong(string $key): bool
    {
        return Keys::isStrong($key, $this->words);
    }

    /** True when the key is sensitive and contains a word such as "password". */
    public function hasStrong(string $key): bool
    {
        return Keys::hasStrong($key, $this->words) && in_array($this->textRule($key), [Secret::Yes, Secret::Unclear], true);
    }

    /** @phpstan-assert-if-true list<mixed> $value */
    public static function isList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value);
    }

    /**
     * Applies the key rules to the keys and the text rules to the texts, at all
     * depths. A list gives its own key to its items.
     *
     * @param  string  $parent  The key that has the value.
     */
    public function deep(mixed $value, string $parent = ''): mixed
    {
        if (is_int($value) && $this->ofUser) {
            return Cards::filter((string) $value) === (string) $value ? $value : Scrubber::FILTERED;
        }
        if (is_string($value)) {
            return $this->text($value, $parent);
        }
        if (self::isList($value)) {
            foreach ($value as $index => $item) {
                $value[$index] = $this->deep($item, $parent);
            }

            return $value;
        }
        if (is_array($value)) {
            return $this->fields($value, $parent);
        }

        return $value instanceof stdClass ? (object) $this->fields((array) $value, $parent) : $value;
    }

    /**
     * The fields of an object. After the limit, it is still an object with its keys.
     *
     * @param  array<mixed>  $fields
     * @return array<mixed>
     */
    private function fields(array $fields, string $parent): array
    {
        $read = $this->reader($fields, $parent);
        foreach ($fields as $key => $value) {
            $fields[$key] = $read((string) $key, $value);
        }

        return $fields;
    }

    /**
     * The rules for each key of an object and its value.
     *
     * @param  array<mixed>  $fields
     * @return Closure(string, mixed): mixed
     */
    public function reader(array $fields, string $parent = ''): Closure
    {
        $isOauth = false;
        foreach ($this->isInput ? [] : self::OAUTH_NAMES as $name) {
            $isOauth = $isOauth || array_key_exists($name, $fields);
        }
        $hasState = array_key_exists(self::STATE, $fields);

        return fn(string $key, mixed $value): mixed => ($isOauth && Keys::isCode($key) ? $this->ofInput() : $this)->entry($key, $value, $parent, $hasState);
    }

    /**
     * The value of a key after the rules.
     *
     * @param  bool  $hasState  The object also has the key STATE.
     */
    public function entry(string $key, mixed $value, string $parent = '', bool $hasState = false): mixed
    {
        Budget::take(strlen($key));
        // The rule for the key of a number is fast, so a number does not need the limit.
        if (Budget::isOver() && ! is_int($value) && ! is_float($value)) {
            return self::isPlain($value) ? $value : Budget::TRUNCATED;
        }
        $isObject = $value instanceof stdClass || (is_array($value) && ! array_is_list($value));
        if ($this->hides($key, $value, $isObject, $parent, $hasState)) {
            return self::isPlain($value) && ! $this->hasProjectWord($key) ? $value : Scrubber::FILTERED;
        }
        if (! is_string($value) && ! is_array($value) && ! $isObject) {
            return $this->deep($value);
        }
        // A list in PHP can be an object with the keys "0", "1" and more. A long
        // name goes to no item.
        $name = match (true) {
            $key === '' || Ascii::isDigits($key) => $parent,
            strlen($key) > Keys::MAX_PARENT => '',
            default => $key,
        };

        return (is_string($value) && ! str_contains($value, '{') ? $this : $this->under($name))->deep($value, $name);
    }

    /** True when the key tells that the full value is a secret. */
    private function hides(string $key, mixed $value, bool $isObject, string $parent = '', bool $hasState = false): bool
    {
        $rule = $this->rule($key, $parent);

        return match ($rule) {
            Secret::Unclear => (new Facts($key, $parent, $hasState))->holdsSecret($value),
            Secret::Random => Facts::isRandomField($key, $value),
            default => $rule !== Secret::No && ($rule !== Secret::NotObject || ! $isObject),
        };
    }

    /** True for a value that is never a secret: null, true, false and an empty value. */
    public static function isPlain(mixed $value): bool
    {
        return $value === null || is_bool($value) || $value === [] || (is_string($value) && Fields::isPlainText($value))
            || ($value instanceof stdClass && (array) $value === []);
    }

    /** The fields of a context after the rules. A context is always an object. */
    public function context(string $name, mixed $value): mixed
    {
        if (! is_array($value)) {
            return $this->entry($name, $value);
        }
        Budget::take(strlen($name));
        if (! $this->hides($name, $value, ! array_is_list($value))) {
            return $this->under($name)->deep($value, $name);
        }

        return array_map(fn(mixed $item): mixed => self::isPlain($item) && ! $this->hasProjectWord($name) ? $item : Scrubber::FILTERED, $value);
    }

    /** Applies the text rules to one text. */
    public function text(string $text, string $parent = ''): string
    {
        if ($text === '') {
            return $text;
        }
        if (Budget::isOver()) {
            return Budget::TRUNCATED;
        }
        $isQuery = ! $this->isInput && $parent !== '' && str_contains($text, '=') && Keys::isRequest($parent) && self::isPairs($text)
            && (Keys::isInput($parent) || $this->hasSecretCode($text, $parent));
        // A cut puts "..." after the end of JSON text.
        $end = $text[0] === '"' && str_ends_with($text, '...') ? '...' : '';
        try {
            return Budget::read($text, fn(): string => Text::values(substr($text, 0, strlen($text) - strlen($end)), $parent, $isQuery ? $this->ofInput() : $this) . $end);
        } catch (Throwable) {
            // The event must go out, and a text that no rule read must not.
            return Scrubber::FILTERED;
        }
    }

    /** True when a "code" in the pairs of a query is a code of one use. */
    private function hasSecretCode(string $text, string $parent): bool
    {
        foreach ($this->inAnswer ? [] : explode('&', $text) as $pair) {
            [$key, $value] = explode('=', $pair, 2) + [1 => ''];
            if (Keys::isCode($key) && (new Facts($key, $parent))->isSecretText($value)) {
                return true;
            }
        }

        return false;
    }

    /** True for k=v pairs joined by "&": each key is not empty and has no white space. */
    private static function isPairs(string $text): bool
    {
        foreach (explode('&', $text) as $pair) {
            if (preg_match('~^[^=\s]++=~', $pair) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Applies the rules to the headers of a request.
     *
     * @param  array<mixed>  $headers
     * @return array<mixed>
     */
    public function headers(array $headers): array
    {
        foreach ($headers as $name => $value) {
            $lower = strtolower((string) $name);
            if (in_array($lower, self::SECRET_HEADERS, true)) {
                $headers[$name] = $value === '' ? $value : Scrubber::FILTERED;

                continue;
            }
            $hasUrl = in_array($lower, self::URL_HEADERS, true);
            $value = $this->entry((string) $name, $hasUrl ? $this->urlFirst($value) : $value);
            $headers[$name] = is_string($value) && $hasUrl ? $this->readUrl($value) : $value;
        }

        return $headers;
    }

    /**
     * Applies the rules to the data of a breadcrumb. It can have the URL and the
     * query of a request.
     */
    public function crumb(mixed $data): mixed
    {
        $input = $this->ofInput();
        if (is_array($data) && isset($data['url'])) {
            $data['url'] = $input->urlFirst($data['url']);
        }
        $data = $this->deep($data);
        if (! is_array($data)) {
            return $data;
        }
        if (is_string($data['url'] ?? null)) {
            $data['url'] = $input->readUrl($data['url']);
        }
        if (is_string($data['http.query'] ?? null)) {
            $query = $data['http.query'];
            $data['http.query'] = str_starts_with($query, '?') ? '?' . $input->query(substr($query, 1)) : $input->query($query);
        }

        return $data;
    }

    /**
     * Scrubs a body that is a text. JSON text gets the key rules on its keys, also
     * when it is cut. A form body and k=v pairs get the rules of query(), and a
     * body that is one URL gets the rules of url().
     */
    public function body(string $body, bool $isForm): string
    {
        $start = $body[strspn($body, " \t\n\v\f\r")] ?? '';
        if (($start === '{' || $start === '[') && ! str_starts_with(ltrim($body), Scrubber::FILTERED)) {
            [$isValid, $value] = Json::decode($body);
            $json = $isValid ? Json::encode($this->keysAndNumbers($this->deep($value), '')) : null;
            if ($json === null) {
                $clean = $this->text(Json::keys($body, '', true, 0, $this));

                return self::hasWord(self::CLEAN_PAIR, $clean) ? Scrubber::FILTERED : $clean;
            }

            // The body can have each line of a private key in its own string.
            return str_contains($json, 'PRIVATE KEY') ? Text::privateKeys($json) : $json;
        }

        if (preg_match(self::ONLY_URL, $body) === 1) {
            // The password can have "?" or "#", and only the rules for a text know its end.
            return $this->url($this->text($body));
        }

        $clean = $isForm || self::isPairs($body) ? $this->query($body) : $this->text($body);
        if ($isForm || self::hasOwnNames($body)) {
            return $clean;
        }
        if ($start !== '<') {
            return Words::hasSensitive($body) ? Scrubber::FILTERED : $clean;
        }
        // The rules read the text of an XML element, but not its attributes.
        $isRead = preg_match_all(self::ATTRIBUTES, $body, $tags);

        return $isRead === false || self::hasWord(self::CLEAN_TAG, $clean) || Words::hasSensitive(implode(' ', $tags[0]))
            ? Scrubber::FILTERED
            : $clean;
    }

    /** True for a form and for a URL. There, the rules know the name of each value. */
    public static function hasOwnNames(string $body): bool
    {
        return preg_match(self::ONLY_URL, $body) === 1 || (preg_match('~\s~', trim($body)) === 0 && self::isPairs($body));
    }

    /** True for a text with a sensitive word that is not the name of a filtered value. */
    private static function hasWord(string $filtered, string $clean): bool
    {
        $rest = preg_replace($filtered, '', $clean);

        return $rest === null || Words::hasSensitive($rest);
    }

    /**
     * Applies the rules to a query or a body that PHP read. A client can send JSON
     * text or a token with the content type of a form. PHP then reads it as a key.
     */
    public function fieldsOfBody(mixed $value): mixed
    {
        return $this->keysAndNumbers($this->deep($value), '');
    }

    /**
     * Applies the text rules to each key of a body and the card rule to each
     * number. So a token as a key does not stay.
     */
    private function keysAndNumbers(mixed $value, string $parent): mixed
    {
        if (is_int($value) || is_float($value)) {
            $number = (string) Json::encode($value);

            return Cards::filterAll($number) === $number ? $value : Scrubber::FILTERED;
        }
        if (self::isList($value)) {
            foreach ($value as $index => $item) {
                $value[$index] = $this->keysAndNumbers($item, $parent);
            }

            return $value;
        }
        if (! is_array($value) && ! $value instanceof stdClass) {
            return $value;
        }
        $names = [];
        foreach ((array) $value as $key => $item) {
            $names[$key] = $this->text((string) $key);
        }
        // Two keys can get the same name. No value goes away.
        $used = array_filter($names, static fn(string $name, int|string $key): bool => $name === (string) $key, ARRAY_FILTER_USE_BOTH);
        $counts = [];
        $fields = [];
        foreach ((array) $value as $key => $item) {
            $name = $unique = $names[$key];
            while ($name !== (string) $key && isset($used[$unique])) {
                $counts[$name] = ($counts[$name] ?? 1) + 1;
                $unique = $name . ' ' . $counts[$name];
            }
            $used[$unique] = $name;
            $fields[$unique] = $this->keysAndNumbers($item, (string) $key);
        }

        return is_array($value) ? $fields : (object) $fields;
    }

    /**
     * Applies the rules for a URL before the rules for a text. A rule for a text
     * can filter one part of a parameter, and then the parameter has no full secret.
     */
    private function urlFirst(mixed $value): mixed
    {
        return is_string($value) && preg_match('~^[a-z][a-z0-9+.\-]*+://~i', $value) === 1 ? $this->readUrl($value) : $value;
    }

    private function readUrl(string $url): string
    {
        return Budget::read($url, fn(): string => $this->url($url));
    }

    /**
     * Scrubs a URL: its login, the parts of its path, its query and its fragment.
     *
     * @param  string  $transaction  It can be the template of the route.
     */
    public function url(string $url, string $transaction = ''): string
    {
        // This rule needs the full URL.
        $url = Webhooks::filter($url) ?? Scrubber::NOT_SCRUBBED;
        $query = strpos($url, '?');
        $parts = explode('#', $this->longPassword($url, $query === false ? strlen($url) : $query + 1), 2);

        return $this->pathAndQuery($parts[0], $transaction) . (isset($parts[1]) ? '#' . $this->fragment($parts[1]) : '');
    }

    private function pathAndQuery(string $url, string $transaction): string
    {
        $parts = explode('?', $url, 2);

        return $this->path($parts[0], $transaction) . (isset($parts[1]) ? '?' . $this->query($parts[1]) : '');
    }

    /** The fragment can have a route of the page (#/reset?token=x) or parameters (#access_token=x). */
    private function fragment(string $fragment): string
    {
        return match (true) {
            str_contains($fragment, '?') || str_starts_with($fragment, '/') || str_starts_with($fragment, '!') => $this->pathAndQuery($fragment, ''),
            str_contains($fragment, '=') => $this->query($fragment),
            default => $this->text($fragment),
        };
    }

    /**
     * Scrubs a URL with no query. A part of the path becomes [Filtered] when the
     * route gives it a secret name, or when it is like a token.
     */
    public function path(string $url, string $transaction = ''): string
    {
        $host = Text::hostLength($url);
        $path = explode('/', substr($url, $host));
        $kinds = $transaction === '' ? [] : Route::parts($transaction, substr($url, $host), $this);
        foreach ($path as $index => $part) {
            if (($kinds[$index] ?? null) === Route::SECRET && ! Fields::isPlainText($part)) {
                $path[$index] = Scrubber::FILTERED;
            }
        }
        // The rules for a text read the full URL, for example its login.
        $url = $this->text(substr($url, 0, $host) . implode('/', $path));
        $host = Text::hostLength($url);
        $path = explode('/', substr($url, $host));
        foreach ($path as $index => $part) {
            $path[$index] = Text::isTokenLike($part) && ($kinds[$index] ?? null) !== Route::USUAL ? Scrubber::FILTERED : $this->text($part);
        }
        $rest = implode('/', $path);
        if (preg_match('~%(?:2F|3A)~i', $rest) === 1) {
            // A URL with a login can be in more than one part.
            $decoded = urldecode($rest);
            $rest = $this->text($decoded) === $decoded ? $rest : '/' . Scrubber::FILTERED;
        }

        return substr($url, 0, $host) . $rest;
    }

    /** Applies the key rules to the names and the text rules to the values of k=v pairs joined by "&". */
    public function query(string $query): string
    {
        // These rules need the full text, because "&amp;" also divides the
        // parameters, and a private key has "=" at its end.
        $query = Webhooks::filter($query) ?? Scrubber::NOT_SCRUBBED;
        $query = str_contains($query, 'PRIVATE KEY') ? Text::privateKeys($query) : $query;
        $pairs = explode('&', $this->longPassword($query, 0));
        foreach ($pairs as $index => $pair) {
            [$key, $value] = explode('=', $pair, 2) + [1 => ''];
            if ($key === $pair) {
                // A query with no "=" is a text.
                $pairs[$index] = $this->text($pair);

                continue;
            }
            $name = urldecode($key);
            if (strlen($name) >= self::SHORTEST_SECRET && $this->text($name) !== $name) {
                // The key can be a token, or a URL with a login.
                $text = $this->text($key);
                $key = $text !== $key ? $text : Scrubber::FILTERED;
                $pairs[$index] = $key . '=' . $value;
            }
            $stays = Fields::isPlainText($value) && ! $this->hasProjectWord($name);
            if (! $stays && $this->isSecretPair($name, $value)) {
                $pairs[$index] = $key . '=' . Scrubber::FILTERED;
            } elseif ($value !== '') {
                $text = $this->text($value);
                $isSecret = Text::emails($value) !== $value || $this->hasEscapedSecret($value) || $this->isEncodedSecret($text);
                $pairs[$index] = $key . '=' . ($isSecret ? Scrubber::FILTERED : $text);
            }
        }

        return implode('&', $pairs);
    }

    /** True for a secret name before "=" and a backslash. The end of its value is not clear. */
    private function hasEscapedSecret(string $value): bool
    {
        if (! str_contains($value, '\\') && ! str_contains($value, '%5')) {
            return false;
        }
        $names = preg_match_all('~([A-Za-z0-9_.\-\[\]]{1,64})=\\\\~', urldecode($value), $found);
        foreach ($found[1] as $name) {
            if ($this->isSecretPair($name, '\\')) {
                return true;
            }
        }

        return $names === false;
    }

    /** True when an encoded value has a secret, for example "Bearer%20abc.def-123456". */
    private function isEncodedSecret(string $value): bool
    {
        if (strpbrk($value, '%+') === false) {
            return false;
        }
        $decoded = urldecode($value);

        return $decoded !== $value && $this->text($decoded) !== $decoded;
    }

    /**
     * Filters a password that has "&" or "#" and then an "@":
     * password=a&b#c@db.test. The pairs start at the index. The password goes to the
     * end of the part with the last "@".
     */
    private function longPassword(string $text, int $start): string
    {
        $last = strrpos($text, '@');
        if ($last === false) {
            return $text;
        }
        foreach (explode('&', substr($text, $start)) as $pair) {
            $end = $start + strlen($pair);
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            if (! Fields::isPlainText($value) && Keys::isPassword($name) && $this->isSecretPair(urldecode($name), $value)) {
                $at = $end - strlen($value);
                if ($last < $at || ($last <= $end && ! str_contains($value, '#'))) {
                    break;
                }

                return substr($text, 0, $at) . Scrubber::FILTERED . substr($text, $last + strcspn($text, '&#', $last));
            }
            $start = $end + 1;
        }

        return $text;
    }
}
