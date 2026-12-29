<?php

declare(strict_types=1);

namespace Mothtrap;

use Mothtrap\Scrub\Ascii;
use Mothtrap\Scrub\Budget;
use Mothtrap\Scrub\Cards;
use Mothtrap\Scrub\Facts;
use Mothtrap\Scrub\Json;
use Mothtrap\Scrub\Keys;
use Mothtrap\Scrub\Rules;
use Mothtrap\Scrub\Secret;
use Mothtrap\Scrub\Text;
use Mothtrap\Scrub\Words;
use Throwable;

/**
 * Removes secrets before the event leaves the app. The rules start from the default
 * rules of the Mothtrap server: tests/Fixtures/filter-cases.json has its cases. The
 * SDK also filters some values that the server keeps, for example an email address
 * in a text and a random value under "key". ServerRulesTest has the differences.
 *
 * The rules look for credentials: passwords, tokens, keys, cookies, the logins
 * of a URL, private keys and card numbers. The secret becomes [Filtered], and
 * the text around it stays. An email address, a name and a phone number stay.
 *
 * The namespace Mothtrap\Scrub has the rules. Keys tells which key has a secret.
 * Text, Fields, Json, Logins, Webhooks and Cards read a text. Rules applies them
 * to one place of an event.
 */
final class Scrubber
{
    public const FILTERED = '[Filtered]';

    /**
     * Goes in place of a whole text when PCRE stops at one of its limits,
     * for example pcre.backtrack_limit. The text can still have a secret.
     */
    public const NOT_SCRUBBED = '[Filtered: the SDK could not scrub this text]';

    /**
     * scrubStart() reads this many more characters than the cut keeps. A secret
     * can have its end there.
     */
    private const CUT_MARGIN = 1024;

    /** An object with this number of characters as JSON can use much of the limit. */
    private const LARGE = 10_000;

    /** The rules for the data that the app writes. */
    private Rules $data;

    /** The rules for the source lines of a frame. */
    private Rules $source;

    /** The rules for a query, a body and the headers. */
    private Rules $input;

    /**
     * @param  list<string>  $extraWords  More words of the app.
     * @param  list<string>  $allowed  The keys that the default key rules do not filter. The text rules still apply to their values.
     */
    public function __construct(array $extraWords = [], array $allowed = [])
    {
        $words = array_values(array_filter(array_map(Keys::normal(...), $extraWords), static fn(string $word): bool => $word !== ''));
        $this->data = new Rules($words, array_fill_keys(array_map(Keys::exact(...), $allowed), true));
        $this->input = $this->data->ofInput();
        $this->source = $this->data->ofSource();
    }

    /**
     * A scrubber for the user of an event. There, a phone number with "+" is not
     * a card number.
     *
     * @internal
     */
    public function forUser(): self
    {
        $scrubber = clone $this;
        $scrubber->data = $this->data->ofUser();

        return $scrubber;
    }

    /**
     * Applies the text rules to the id of a user. Many ids have 13 to 19
     * digits, so the card rule does not apply.
     *
     * @internal
     */
    public function scrubId(string $id): string
    {
        return Ascii::isDigits($id) ? $id : Text::values($id, '', $this->data, true);
    }

    /**
     * True when the name of the key tells that its value is a secret. For some
     * names, only the value tells it: see isSecret().
     *
     * @param  string  $parent  The key of the object that has this key.
     */
    public function isSensitive(string $key, string $parent = ''): bool
    {
        return ! in_array($this->data->rule($key, $parent), [Secret::No, Secret::Unclear, Secret::Random], true);
    }

    /**
     * True when the value of this key is a secret. "token_type" with the value
     * "bearer" is not a secret, and with a random value it is one.
     *
     * @internal
     */
    public function isSecret(string $key, mixed $value): bool
    {
        return match ($this->data->rule($key, '')) {
            Secret::Unclear => is_object($value) || (new Facts($key, ''))->holdsSecret($value),
            Secret::Random => Facts::isRandomField($key, $value),
            default => $this->isSensitive($key),
        };
    }

    /**
     * Scrubs a URL: its login, the parts of its path, its query and its fragment.
     *
     * @param  string  $transaction  It can be the template of the route, for example "GET /reset/{token}". Then the name of a parameter tells if a part of the path is a secret.
     */
    public function scrubUrl(string $url, string $transaction = ''): string
    {
        return $this->safeText($url, fn(): string => $this->input->url($url, $transaction));
    }

    /**
     * Applies the key rules to the keys and the text rules to the values of
     * k=v pairs joined by "&".
     */
    public function scrubQueryString(string $query): string
    {
        return $this->safeText($query, fn(): string => $this->input->query($query));
    }

    /**
     * Applies the text rules to a path. A part of 32 or more characters that is
     * like a token also becomes [Filtered].
     */
    public function scrubPath(string $url): string
    {
        return $this->safeText($url, fn(): string => $this->input->path($url));
    }

    /**
     * Applies the text rules to free text, for example an exception message.
     */
    public function scrubText(string $text): string
    {
        return $this->data->text($text);
    }

    /**
     * Applies the text rules to a source line of a frame. Code tells little about a
     * secret, so only a value in quotes after a name such as "password" is one.
     *
     * @internal
     */
    public function scrubLine(string $line): string
    {
        return $this->source->text($line);
    }

    /**
     * Applies the text rules to the start of a text that the SDK cuts. The
     * result has enough characters for the cut, except when the rules make the
     * text shorter.
     *
     * @internal
     *
     * @param  int  $length  The number of characters that the cut keeps.
     */
    public function scrubStart(string $text, int $length): string
    {
        $start = Serializer::start($text, $length + 2 * self::CUT_MARGIN);
        $scrubbed = $this->filterEncodedAt($this->data->text($start), $length);
        if (strlen($start) === strlen($text)) {
            return $scrubbed;
        }
        // The end can have a part of a secret, for example of a card number. But
        // the text up to the last [Filtered] has no open secret.
        $size = max(0, strlen($scrubbed) - self::CUT_MARGIN);
        foreach ([self::FILTERED, self::NOT_SCRUBBED, Budget::TRUNCATED] as $mark) {
            $last = strrpos($scrubbed, $mark);
            $size = $last === false ? $size : max($size, $last + strlen($mark));
        }

        return function_exists('mb_strcut') ? mb_strcut($scrubbed, 0, $size, 'UTF-8') : substr($scrubbed, 0, $size);
    }

    /**
     * Filters the encoded word at the cut, for example "%20ghp_...", when it has a
     * secret. The rules for a query decode it only after the cut, and then the
     * start of the secret is not sufficient to find it.
     */
    private function filterEncodedAt(string $text, int $length): string
    {
        if (! str_contains($text, '%')) {
            return $text;
        }
        // The cut also makes room for "...".
        $cut = strlen(Serializer::start($text, max(0, $length - 3)));
        $before = preg_split('~[\s&=+]|%20~', substr($text, max(0, $cut - self::CUT_MARGIN), min($cut, self::CUT_MARGIN)));
        $after = preg_split('~[\s&=+]|%20~', substr($text, $cut, self::CUT_MARGIN), 2);
        if ($before === false || $after === false) {
            return self::NOT_SCRUBBED;
        }
        $start = $before[count($before) - 1];
        $decoded = urldecode($start . $after[0]);

        return $this->data->text($decoded) === $decoded
            ? $text
            : substr($text, 0, $cut - strlen($start)) . self::FILTERED . substr($text, $cut + strlen($after[0]));
    }

    /**
     * Applies the key rules to the keys and the text rules to the texts, at all
     * depths. A text with JSON also gets the key rules on its keys.
     *
     * @param  string  $parent  The key that has this value.
     */
    public function scrubDeep(mixed $value, string $parent = ''): mixed
    {
        return $this->safe($value, fn(): mixed => ($parent === '' ? $this->data : $this->data->under($parent))->deep($value, $parent));
    }

    /**
     * Does the work of scrubDeep() for the input of a request, where a "code" is
     * a code of one use.
     *
     * @internal
     */
    public function scrubInput(mixed $value): mixed
    {
        return $this->safe($value, fn(): mixed => $this->input->fieldsOfBody($value));
    }

    /**
     * Applies the key rules to the tags. A tag has no parent.
     *
     * @internal
     *
     * @param  array<mixed>  $tags
     * @return array<mixed>
     */
    public function scrubTags(array $tags): array
    {
        foreach ($tags as $key => $value) {
            $tags[$key] = $this->safe($value, fn(): mixed => $this->data->entry((string) $key, $value));
        }

        return $tags;
    }

    /**
     * @internal
     *
     * @param  array<mixed>  $contexts
     * @return array<mixed>
     */
    public function scrubContexts(array $contexts): array
    {
        return $this->scrubData($contexts, [])[0];
    }

    /**
     * Applies the key rules to the contexts and to "extra", the small values first.
     * One large value can use the limit of the event. The small values, for example
     * the id of an order, tell most about the error.
     *
     * @internal
     *
     * @param  array<mixed>  $contexts
     * @param  array<mixed>  $extra
     * @return array{array<mixed>, array<mixed>}
     */
    public function scrubData(array $contexts, array $extra): array
    {
        $clean = [$contexts, $extra];
        $rules = [$this->data->context(...), $this->data->reader($extra)];
        $sizes = [];
        foreach ($clean as $part => $values) {
            foreach ($values as $key => $value) {
                $sizes[] = [self::size($value), $part, $key];
            }
        }
        usort($sizes, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        foreach ($sizes as [, $part, $key]) {
            $value = $clean[$part][$key];
            $sorted = self::smallFirst($value);
            $result = $this->safe($value, static fn(): mixed => $rules[$part]((string) $key, $sorted));
            // The fields go back to their order.
            $clean[$part][$key] = is_array($value) && is_array($result) ? array_replace(array_intersect_key($value, $result), $result) : $result;
        }

        return $clean;
    }

    /**
     * Sorts the fields of a large object by their size. A large field then does not
     * use the limit of the small fields after it.
     */
    private static function smallFirst(mixed $value): mixed
    {
        if (! is_array($value) || array_is_list($value) || self::size($value) < self::LARGE) {
            return $value;
        }
        $sizes = array_map(self::size(...), $value);
        asort($sizes);

        return array_replace($sizes, $value);
    }

    private static function size(mixed $value): int
    {
        return match (true) {
            is_string($value) => strlen($value),
            is_array($value) || is_object($value) => strlen((string) json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR)),
            default => 0,
        };
    }

    /**
     * Applies the key rules to a key that the SDK cuts. Its end can tell that the
     * value is a secret, for example "..._password". The rules do not read a very
     * long key, so its value is a secret.
     *
     * @internal
     */
    public function scrubCutKey(string $key, mixed $value): mixed
    {
        return Rules::isPlain($value) || (strlen($key) <= self::CUT_MARGIN && ! $this->isSecret($key, $value)) ? $value : self::FILTERED;
    }

    /**
     * Applies the key rules to the headers. The value of a header with a login or
     * a cookie becomes [Filtered], and "Referer" and "Origin" get the URL rules.
     *
     * @internal
     *
     * @param  array<mixed>  $headers
     * @return array<mixed>
     */
    public function scrubHeaders(array $headers): array
    {
        return (array) $this->safe($headers, fn(): array => $this->input->headers($headers));
    }

    /**
     * Applies the key rules to the data of a breadcrumb. The field "url" gets the
     * URL rules, and "http.query" gets the query rules.
     *
     * @internal
     */
    public function scrubCrumb(mixed $data): mixed
    {
        return $this->safe($data, fn(): mixed => $this->data->crumb($data));
    }

    /**
     * Scrubs a request body that is a string. JSON text, also cut JSON text, gets
     * the key rules on its keys. A form body or k=v pairs get the query rules.
     */
    public function scrubBody(string $body, bool $form = false): string
    {
        return $this->safeText($body, fn(): string => $this->input->body($body, $form));
    }

    /**
     * True when a body has a word such as "password" after its cut. Each value of a
     * form has a name, so the word tells nothing about the other values.
     *
     * @internal
     */
    public function hasSecretAfter(string $body, string $cut): bool
    {
        // [Filtered] can be longer than the secret. So the look starts before the cut.
        $start = strlen($cut) - 64 - strlen(self::FILTERED) * substr_count($cut, self::FILTERED);

        return ! Rules::hasOwnNames($body) && Words::hasSensitive(substr($body, max(0, $start)));
    }

    /**
     * Applies the key rules to JSON text, also when it does not parse. Each
     * "key": value with a sensitive key gets "key": "[Filtered]". The value
     * can end at the end of the text.
     *
     * @param  string  $parent  The key that has this text.
     */
    public function filterJsonKeys(string $text, string $parent = ''): string
    {
        return Json::keys($text, $parent, true, 0, $this->data);
    }

    public function scrubCardNumbers(string $text): string
    {
        return Cards::filter($text, false, $this->data->ofUser);
    }

    /**
     * Filters the full value when a rule fails. The event must still go out.
     *
     * @param  callable(): mixed  $rules
     */
    private function safe(mixed $value, callable $rules): mixed
    {
        try {
            return $rules();
        } catch (Throwable) {
            return is_array($value) ? array_map(static fn(): string => self::FILTERED, $value) : self::FILTERED;
        }
    }

    /**
     * @param  callable(): string  $rules
     */
    private function safeText(string $text, callable $rules): string
    {
        try {
            return $text === '' ? '' : Budget::read($text, $rules);
        } catch (Throwable) {
            return self::FILTERED;
        }
    }
}
