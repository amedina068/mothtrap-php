<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

use ArrayObject;
use Mothtrap\Scrubber;
use stdClass;

/**
 * The rules of the app for one place of an event. A place is the data that the
 * app writes, or the input of a request.
 *
 * @internal
 */
final class Rules
{
    /** The key that is next to "code" in the answer of an OAuth server. */
    public const STATE = 'state';

    /** The parameters that come with the "code" of an OAuth request. */
    private const OAUTH_NAMES = ['grant_type', 'redirect_uri', 'code_verifier'];

    /** The headers that hold a login or a cookie. */
    private const SECRET_HEADERS = ['authorization', 'proxy-authorization', 'cookie', 'set-cookie'];

    /** The headers that hold a URL. */
    private const URL_HEADERS = ['referer', 'origin'];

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

    /** The rules for a line of source code: a value in quotes is a secret only after a name such as "password". */
    public function ofSource(): self
    {
        $rules = clone $this;
        $rules->isSource = true;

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

        return $rule === Secret::Unclear ? (new Facts($key, ''))->isSecretText($value) : $rule !== Secret::No;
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
     * @param  array<mixed>  $fields
     * @return array<mixed>
     */
    private function fields(array $fields, string $parent): array
    {
        $isOauth = false;
        foreach ($this->isInput ? [] : self::OAUTH_NAMES as $name) {
            $isOauth = $isOauth || array_key_exists($name, $fields);
        }
        $hasState = array_key_exists(self::STATE, $fields);
        foreach ($fields as $key => $value) {
            $key = (string) $key;
            $fields[$key] = ($isOauth && Keys::isCode($key) ? $this->ofInput() : $this)->entry($key, $value, $parent, $hasState);
        }

        return $fields;
    }

    /**
     * The value of a key after the rules.
     *
     * @param  bool  $hasState  The object also has the key STATE.
     */
    public function entry(string $key, mixed $value, string $parent = '', bool $hasState = false): mixed
    {
        $rule = $this->rule($key, $parent);
        if ($rule === Secret::Unclear) {
            $rule = (new Facts($key, $parent, $hasState))->holdsSecret($value) ? Secret::Yes : Secret::No;
        }
        $isObject = $value instanceof stdClass || (is_array($value) && ! array_is_list($value));
        if ($rule !== Secret::No && ($rule !== Secret::NotObject || ! $isObject)) {
            return self::isPlain($value) && ! $this->hasProjectWord($key) ? $value : Scrubber::FILTERED;
        }
        if (! is_string($value) && ! is_array($value) && ! $isObject) {
            return $value;
        }
        // A list in PHP can be an object with the keys "0", "1" and more. A long
        // name goes to no item.
        $name = match (true) {
            $key === '' || ctype_digit($key) => $parent,
            strlen($key) > Keys::MAX_PARENT => '',
            default => $key,
        };

        return (is_string($value) && ! str_contains($value, '{') ? $this : $this->under($name))->deep($value, $name);
    }

    /** True for a value that is never a secret: null, true, false and an empty value. */
    private static function isPlain(mixed $value): bool
    {
        return $value === null || is_bool($value) || $value === [] || (is_string($value) && Fields::isPlainText($value))
            || ($value instanceof stdClass && (array) $value === []);
    }

    /** Applies the text rules to one text. */
    public function text(string $text, string $parent = ''): string
    {
        if ($text === '') {
            return $text;
        }
        $isQuery = ! $this->isInput && $parent !== '' && str_contains($text, '=') && Keys::isRequest($parent) && self::isPairs($text)
            && (Keys::isInput($parent) || $this->hasSecretCode($text, $parent));

        return Text::values($text, $parent, $isQuery ? $this->ofInput() : $this);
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
            $value = $this->entry((string) $name, $value);
            $headers[$name] = is_string($value) && in_array($lower, self::URL_HEADERS, true) ? $this->url($value) : $value;
        }

        return $headers;
    }

    /**
     * Applies the rules to the data of a breadcrumb. It can have the URL and the
     * query of a request.
     */
    public function crumb(mixed $data): mixed
    {
        $data = $this->deep($data);
        if (! is_array($data)) {
            return $data;
        }
        $input = $this->ofInput();
        if (is_string($data['url'] ?? null)) {
            $data['url'] = $input->url($data['url']);
        }
        if (is_string($data['http.query'] ?? null)) {
            $query = $data['http.query'];
            $data['http.query'] = str_starts_with($query, '?') ? '?' . $input->query(substr($query, 1)) : $input->query($query);
        }

        return $data;
    }

    /**
     * Scrubs a body that is a text. JSON text gets the key rules on its keys, also
     * when it is cut. A form body and k=v pairs get the rules of query().
     */
    public function body(string $body, bool $isForm): string
    {
        $start = $body[strspn($body, " \t\n\v\f\r")] ?? '';
        if (($start === '{' || $start === '[') && ! str_starts_with(ltrim($body), Scrubber::FILTERED)) {
            [$isValid, $value] = Json::decode($body);
            $json = $isValid ? Json::encode($this->keysAndNumbers($this->deep($value), '')) : null;
            if ($json === null) {
                return $this->text(Json::keys($body, '', true, 0, $this));
            }

            // The body can have each line of a private key in its own string.
            return str_contains($json, 'PRIVATE KEY') ? Text::privateKeys($json) : $json;
        }

        return $isForm || self::isPairs($body) ? $this->query($body) : $this->text($body);
    }

    /**
     * Applies the text rules to each key of a body and the card rule to each
     * number. So a token as a key does not stay.
     */
    private function keysAndNumbers(mixed $value, string $parent): mixed
    {
        if (is_int($value) || is_float($value)) {
            $number = (string) Json::encode($value);

            return Cards::filter($number, Keys::isPhoneId($parent)) === $number ? $value : Scrubber::FILTERED;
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

        return (object) $fields;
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

        return substr($url, 0, $host) . implode('/', $path);
    }

    /** Applies the key rules to the names and the text rules to the values of k=v pairs joined by "&". */
    public function query(string $query): string
    {
        // This rule needs the full text, because "&amp;" also divides the parameters.
        $query = Webhooks::filter($query) ?? Scrubber::NOT_SCRUBBED;
        $pairs = explode('&', $this->longPassword($query, 0));
        foreach ($pairs as $index => $pair) {
            [$key, $value] = explode('=', $pair, 2) + [1 => ''];
            if ($key === $pair) {
                // A query with no "=" is a text.
                $pairs[$index] = $this->text($pair);

                continue;
            }
            $name = urldecode($key);
            $stays = Fields::isPlainText($value) && ! $this->hasProjectWord($name);
            if (! $stays && $this->isSecretPair($name, $value)) {
                $pairs[$index] = $key . '=' . Scrubber::FILTERED;
            } elseif ($value !== '') {
                $text = $this->text($value);
                $pairs[$index] = $key . '=' . ($text === $value && $this->isEncodedSecret($value) ? Scrubber::FILTERED : $text);
            }
        }

        return implode('&', $pairs);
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
