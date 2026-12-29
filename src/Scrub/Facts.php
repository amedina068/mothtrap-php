<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

use stdClass;

/**
 * What a key with the rule Unclear tells about its value. The rules read the key
 * one time, and then each item of a long list needs only these facts.
 *
 * @internal
 */
final class Facts
{
    /** The names of the validation rules of Laravel, for example "required|min:8". */
    private const VALIDATION_RULES = [
        'required', 'required_if', 'required_unless', 'required_with', 'required_without', 'nullable', 'sometimes', 'present',
        'filled', 'prohibited', 'bail', 'string', 'integer', 'numeric', 'boolean', 'array', 'date', 'json', 'file', 'digits',
        'digits_between', 'min', 'max', 'size', 'between', 'confirmed', 'same', 'different', 'regex', 'in', 'not_in', 'exists',
        'unique', 'email', 'url', 'uuid', 'ulid', 'alpha', 'alpha_num', 'alpha_dash', 'lowercase', 'uppercase', 'starts_with',
        'ends_with', 'current_password',
    ];

    private const STORES = [
        'array', 'cache', 'cookie', 'cookies', 'database', 'db', 'dynamodb', 'file', 'files', 'memcached', 'memory', 'mongodb',
        'mysql', 'postgres', 'redis', 'sqlite',
    ];

    /** The names of an algorithm that have a digit. */
    private const ALGORITHM = '~^(?:argon2(?:i|d|id)?|pbkdf2(?:_sha256)?|md5|sha-?(?:1|256|384|512)|hs(?:256|384|512)|rs(?:256|512)|es256|ed25519)$~iD';

    /** The end of the note in a list or an object that lost items. */
    private const NOTE = '~^\[[0-9]++ more (?:items|keys)\]$|^\[Truncated\]$~D';

    private const PLAIN = ['', 'true', 'false', 'null'];

    /** The key is longer than each usual key, so its value is a secret. */
    private readonly bool $isLong;

    private readonly ?Usual $usual;

    private readonly bool $inValidation;

    private readonly bool $inMessages;

    private readonly bool $isCode;

    private readonly bool $inInput;

    private readonly bool $isHolder;

    /**
     * @param  bool  $hasState  The object also has "state", as the answer of an OAuth server has.
     */
    public function __construct(string $key, string $parent, private readonly bool $hasState = false)
    {
        $this->isLong = strlen($key) > Keys::MAX_KEY;
        if ($this->isLong) {
            $key = $parent = '';
        }
        $this->usual = Usual::of($key);
        $this->inValidation = Keys::isUnder($key, $parent, Keys::VALIDATIONS);
        $this->inMessages = Keys::isUnder($key, $parent, Keys::MESSAGES);
        $this->isCode = Keys::isCode($key);
        $this->inInput = Keys::isInput($parent);
        $this->isHolder = Keys::holder($key) !== null;
    }

    /** Tells if a text or a number is a secret. */
    public function isSecretText(string $value): bool
    {
        if ($this->isLong) {
            return true;
        }
        if ($this->inValidation && (self::isMessage($value) || ($this->inMessages && self::isShortMessage($value)))) {
            return false;
        }
        if ($this->usual !== null) {
            return match ($this->usual) {
                Usual::Id => false,
                Usual::Count, Usual::Usage => ! self::isCount($value),
                Usual::Word => ! self::isUsualWord($value),
                Usual::Mark => ! self::isMark($value) && ! self::isUsualWord($value),
                Usual::Check => ! in_array($value, ['pass', 'fail', 'unavailable', 'unchecked'], true),
                Usual::Text => self::isLongToken($value),
                default => ! self::hasForm($this->usual, $value),
            };
        }
        if ($this->inValidation) {
            return true;
        }
        if (! $this->isCode) {
            return self::isToken($value);
        }
        if ($this->hasState) {
            return true;
        }
        if ($this->inInput) {
            return ! self::isCause($value);
        }

        // A code of one use, or a token.
        return preg_match('~^[0-9]{4,8}$~D', $value) === 1 || self::isToken($value);
    }

    /** Tells if an object is a secret. Null tells that the rules must read the object. */
    public function isSecretObject(): ?bool
    {
        return match (true) {
            $this->isLong => true,
            // The rules read the fields of "session_store": {"driver": "redis"}.
            $this->isHolder => false,
            $this->usual === null => $this->isCode ? $this->inInput : $this->inValidation,
            default => match ($this->usual) {
                Usual::Count, Usual::Word, Usual::Mark, Usual::Check => true,
                Usual::Id, Usual::Text => false,
                default => null,
            },
        };
    }

    /** Tells if a value is a secret. In a list, each item counts. */
    public function holdsSecret(mixed $value): bool
    {
        if ($value === null || is_bool($value)) {
            return false;
        }
        if (is_string($value)) {
            return $this->isSecretText($value);
        }
        if (is_int($value) || is_float($value)) {
            return $this->isSecretText((string) Json::encode($value));
        }
        if (Rules::isList($value)) {
            /** @var list<mixed> $value */
            // The list lost items, and one of them can be a secret.
            if ($this->usual !== Usual::Id && self::isNote(end($value))) {
                return true;
            }
            foreach ($value as $item) {
                if ($this->holdsSecret($item)) {
                    return true;
                }
            }

            return false;
        }

        return $this->isSecretObject() ?? (self::hasNote($value)
            || ($this->usual === Usual::Usage ? ! self::hasOnlyNumbers($value) : ! self::hasFields($this->usual, $value)));
    }

    /**
     * Tells if the value of a parameter of a route is a secret.
     *
     * @param  string  $before  The part of the path before it.
     */
    public static function isSecretPart(string $name, string $before, string $value, Secret $rule): bool
    {
        $exact = Keys::exact($name);
        $isId = Ascii::isDigits($value);

        return match ($rule) {
            Secret::No, Secret::Random => false,
            Secret::Unclear => (new self($name, $before))->isSecretText($value),
            // "/pins/44" is a pin on a map, and "/unlock/4821" is a secret.
            Secret::Yes => $exact !== 'pin' || strcasecmp($before, 'pins') !== 0 || ! $isId,
            Secret::Common, Secret::NotObject => match (true) {
                // The id of a record: "/courses/12/sessions/88".
                $isId && ($exact === 'session' || $exact === 'key') => false,
                $exact === 'key' => ! self::isWords($value),
                default => true,
            },
        };
    }

    private static function isNote(mixed $value): bool
    {
        return is_string($value) && preg_match(self::NOTE, $value) === 1;
    }

    private static function hasNote(mixed $value): bool
    {
        foreach (is_iterable($value) || is_object($value) ? (array) $value : [] as $item) {
            if (self::isNote($item) || self::hasNote($item)) {
                return true;
            }
        }

        return false;
    }

    private static function hasOnlyNumbers(mixed $value): bool
    {
        if ($value === null || is_int($value) || is_float($value)) {
            return true;
        }
        if (is_scalar($value) || Rules::isList($value)) {
            return false;
        }
        foreach ((array) $value as $item) {
            if (! self::hasOnlyNumbers($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * True for an object with only small numbers, usual words and values of this
     * form, for example "password_policy": {"min": 8}.
     */
    private static function hasFields(?Usual $form, mixed $value): bool
    {
        if ($form === null || $value === null || is_bool($value) || is_float($value)) {
            return $form !== null;
        }
        if (is_int($value)) {
            return abs($value) < 1000;
        }
        if (is_string($value)) {
            return self::hasForm($form, $value) || self::hasForm(Usual::Klass, $value);
        }
        foreach ((array) $value as $item) {
            if (! self::hasFields($form, $item)) {
                return false;
            }
        }

        return true;
    }

    private static function hasForm(Usual $form, string $value): bool
    {
        if (in_array($value, self::PLAIN, true)) {
            return true;
        }
        $isWord = preg_match('~^[a-z]{1,14}$~D', $value) === 1;

        return match ($form) {
            Usual::Flag => in_array($value, ['0', '1', 'yes', 'no', 'on', 'off', 'auto'], true),
            Usual::Number => self::isCount($value),
            Usual::Date => self::isDate($value),
            Usual::Time => self::isCount($value) || self::isDate($value)
                // "6m0s", "1.5s", "20ms" and "7 days"
                || preg_match('~^(?:[0-9.]{1,6} ?(?:ms|[smhdw]|seconds?|minutes?|hours?|days?)(?![a-z])){1,4}$~D', $value) === 1,
            Usual::Algorithm => $isWord || preg_match(self::ALGORITHM, $value) === 1,
            Usual::Store => in_array($value, self::STORES, true) || self::isClass($value),
            Usual::Klass => $isWord || self::isClass($value),
            Usual::Path => strpbrk($value[0], '/~.') !== false && substr_count($value, '/') > 1 && self::isReadable($value),
            Usual::Host => Logins::isHost(ltrim($value, '.')),
            Usual::Version => preg_match('~^v?[0-9]{1,3}(?:\.[0-9]{1,3})*$~D', $value) === 1,
            Usual::Color => $isWord || preg_match('~^#(?:[0-9a-f]{3}|[0-9a-f]{6})$~iD', $value) === 1,
            Usual::Label => $isWord || preg_match('~^(?=\p{Lu})\p{L}+(?: \p{L}+)+$~uD', $value) === 1,
            Usual::Sentence => self::isMessage($value) || self::isShortMessage($value),
            default => $isWord,
        };
    }

    /** True for a text with no white space and no random part. */
    private static function isReadable(string $value): bool
    {
        return preg_match('~\s~', $value) === 0 && ! self::isLongToken($value);
    }

    /** True for the name of a class with its module: "accounts.User" and "App\\Models\\User". */
    private static function isClass(string $value): bool
    {
        return preg_match('~^[A-Za-z][A-Za-z0-9_]*+(?:[.\\\\][A-Za-z][A-Za-z0-9_]*+)++$~D', $value) === 1 && self::isReadable($value);
    }

    /** True for "2026-12-24", also with a time, and for the time since 1970. */
    private static function isDate(string $value): bool
    {
        return preg_match('~^1(?:[0-9]{9}|[0-9]{12}|[0-9]{15})(?:\.[0-9]+)?$~D', $value) === 1
            || preg_match('~^[0-9]{4}-[0-9]{2}-[0-9]{2}(?:[T ][0-9T :.+\-ZUC]{0,29})?$~D', $value) === 1;
    }

    /**
     * True for the message or the rule of a validation: a text with 3 or more
     * words, or "required|min:8".
     */
    public static function isMessage(string $value): bool
    {
        if (preg_match('~\S\s+\S+\s+\S~', $value) === 1) {
            return ! self::isLongToken($value);
        }

        return self::isValidationRule($value);
    }

    public static function isValidationRule(string $value): bool
    {
        $isKnown = false;
        foreach (explode('|', $value) as $rule) {
            [$name, $options] = explode(':', $rule, 2) + [1 => ''];
            if (preg_match('~^[a-z_]+$~D', $name) !== 1) {
                return false;
            }
            if ($name === 'regex' ? ! str_starts_with($options, '/') : self::hasMixedOption($options)) {
                return false;
            }
            $isKnown = $isKnown || in_array($name, self::VALIDATION_RULES, true);
        }

        return $isKnown;
    }

    /** "min:8" and "same:new_password" have no letter and digit in one option. "in:Verano2026!" has. */
    private static function hasMixedOption(string $options): bool
    {
        foreach (explode(',', $options) as $option) {
            if (strpbrk($option, '0123456789') !== false && preg_match('~[A-Za-z]~', $option) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * True for a message of two words: "Too short" and "Session expired.". A text
     * with a digit or a symbol can be a password.
     */
    public static function isShortMessage(string $value): bool
    {
        return preg_match('~^(?=\p{Lu})\p{L}+ \p{L}+\.?$~uD', $value) === 1 && ! self::isLongToken($value);
    }

    /** True for one or more usual words: "LOGIN" and "form_login". A random text has a digit or a long word. */
    private static function isUsualWord(string $value): bool
    {
        return self::isWords($value) && strpbrk($value, '0123456789') === false
            && preg_match('~[^_.]{14}~', Keys::split($value)) === 0;
    }

    /** True for a number of tokens, also as a text, for example in a tag. */
    private static function isCount(string $value): bool
    {
        return preg_match('~^-?[0-9.]{1,12}$~D', $value) === 1;
    }

    /** True for a mark in the text of a language model: "<|endoftext|>", "</s>" and "[PAD]". */
    private static function isMark(string $value): bool
    {
        return preg_match('~^(?:<[A-Za-z_|/ ]{1,32}>|\[[A-Za-z_|/ ]{1,32}\])$~D', $value) === 1 && ! self::isLongToken($value);
    }

    /** The changes between a letter and a digit in a text. */
    private static function changes(string $text): int
    {
        return (int) preg_match_all('~[0-9](?=[^0-9])|[^0-9](?=[0-9])~', $text);
    }

    /**
     * Tells if the value of a key with the rule Secret::Random is a secret. In the
     * object of a session, the rules read each field, so only a text or a list of
     * texts counts there.
     */
    public static function isRandomField(string $key, mixed $value): bool
    {
        if (! Keys::isCodeOrKey($key)) {
            $value = array_filter(Rules::isList($value) ? $value : [$value], is_string(...));
        }

        return self::isRandom($value);
    }

    /**
     * True for a text such as "Zq7Rk2Lm9Xp4Vt8B": one word with a small letter, a
     * capital and a digit, that is not the name of a class. The word can have the
     * marks of a credential, for example "4/0AX4XfWhzq9XkT2mVbR7". A hash with 32 or
     * more characters is also random. In a list and in an object, each item counts.
     */
    public static function isRandom(mixed $value): bool
    {
        if ($value instanceof stdClass || is_array($value)) {
            return array_filter((array) $value, self::isRandom(...)) !== [];
        }
        if (! is_string($value)) {
            return false;
        }

        if (Text::isTokenLike($value) || (self::isMixed($value) && self::isLongToken($value))) {
            return true;
        }
        // "uploads/aB3dE5fG7hJ9kL2mN4.jpg" is the name of a file.
        if (preg_match('~^[A-Za-z0-9._\~+/=|:\-]{16,}+$~D', $value) !== 1 || Text::isUuid($value) || preg_match('~\.(?=[0-9]*+[a-z])[a-z0-9]{1,5}$~D', $value) === 1) {
            return false;
        }
        // Only Base64 ends with "=". There, "+" and "/" are characters of the word.
        $words = str_ends_with($value, '=') ? strtr($value, ['+' => '', '/' => '']) : $value;
        preg_match_all('~[A-Za-z0-9]{16,}+~', $words, $parts);

        return array_filter($parts[0], static fn(string $part): bool => self::isMixed($part) && self::isLongToken($part)) !== [];
    }

    /** True for one word of 16 or more characters with a small letter, a capital and a digit. */
    private static function isMixed(string $value): bool
    {
        return preg_match('~^(?=[^a-z]*+[a-z])(?=[^A-Z]*+[A-Z])(?=[^0-9]*+[0-9])[A-Za-z0-9_\-]{16,}+$~D', $value) === 1;
    }

    /**
     * True for a text that has a long part with letters and digits in no order.
     * The name of a class, for example "PBKDF2SHA1PasswordHasher", and a UUID do
     * not have one.
     */
    private static function isLongToken(string $value): bool
    {
        preg_match_all('~[A-Za-z0-9]{16,}+~', $value, $parts);
        foreach ($parts[0] as $part) {
            // In random text, small letters, capitals and digits change at each second character.
            $kinds = (int) preg_match_all('~[0-9](?=[^0-9])|[A-Z](?=[^A-Z])|[a-z](?=[^a-z])~', $part);
            if (self::changes($part) >= (strlen($part) < 32 ? 5 : 3) || $kinds * 5 >= strlen($part) * 2) {
                return true;
            }
        }

        return false;
    }

    /** True for a name that a person wrote: "site_name", "siteName" and "blue-mug-2". */
    private static function isWords(string $value): bool
    {
        if (strlen($value) > Keys::MAX_PARENT || preg_match('~[A-Za-z]~', $value) !== 1) {
            return false;
        }
        // Random letters have capitals in no order, so their words are short.
        $least = preg_match('~[a-z]~', $value) === 1 && preg_match('~[A-Z]~', $value) === 1 ? 3 : 1;

        return preg_match('~^(?:[0-9]{1,4}|[a-z]{' . $least . ',20})(?:[_.](?:[0-9]{1,4}|[a-z]{' . $least . ',20}))*+$~D', Keys::split($value)) === 1;
    }

    /**
     * True for the form of a token: no white space, and letters and digits in no
     * order. A word with a number, for example "E1001" or "v1beta1", is not a token.
     */
    private static function isToken(string $value): bool
    {
        if (preg_match('~^(?=[^0-9]*[0-9])(?=[^A-Za-z]*[A-Za-z])[A-Za-z0-9._\~+/=|\-]{8,}+$~D', $value) !== 1) {
            return false;
        }
        preg_match_all('~[A-Za-z0-9]{6,}+~', $value, $parts);
        foreach ($parts[0] as $part) {
            if (self::changes($part) >= 3) {
                return true;
            }
        }

        return false;
    }

    /** True for the cause of an error: two or more words, for example "card_declined" and "E_TIMEOUT". */
    private static function isCause(string $value): bool
    {
        return strlen($value) <= Keys::MAX_PARENT && preg_match('~^(?:[A-Za-z][a-z]*|[A-Z]{2,})(?:[_\-.](?:[A-Za-z][a-z]*|[A-Z]{2,}))+$~D', $value) === 1;
    }
}
