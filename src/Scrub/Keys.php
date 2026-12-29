<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

/**
 * The key rules: which key has a secret. They are the rules of the Mothtrap
 * server, and tests/Fixtures/filter-cases.json has their cases.
 *
 * @internal
 */
final class Keys
{
    /**
     * A key that contains one of these words is sensitive. The key is in the form
     * of normal() or split().
     *
     * "ssn" and "dsn" are also in usual names such as "className" and
     * "goods_name". There, a vowel comes after them, because the next word starts
     * with "n". So they match at the start of a part, and before "url", "enc",
     * "id" and all that is not a vowel.
     */
    private const WORDS = '~password|passwd|pwd|passphrase|passcode|contrase|secret|token|auth|credential|cookie|session|sessid'
        . '|csrf|xsrf|jwt|bearer|signature|cvv|(?:api|access|private|encryption|license)_?key'
        . '|(?:access|security|verification)_?code|recovery_?code|otpcode|credit_?card|card_?number'
        . '|(?:^|[^a-z0-9])[sd]sn|[sd]sn(?:url|enc|id|[^aeiou]|$)~D';

    /** Each sensitive key has one of these texts, so a key with none of them needs no more work. */
    private const HINT = '~pass|pwd|contrase|secret|token|auth|cred|cookie|sess|csrf|xsrf|jwt|bearer|sig|dsn|cv[vc]|ssn'
        . '|key|code|clave|card|otp|pin|sid|number|nip|clabe|totp~i';

    /** Short words. They match only a whole part of the key: "otp_code", and not "footprint". */
    private const PART_WORDS = ['sig', 'otp', 'pin', 'sid', 'cvc', 'cvcs', 'ccnumber'];

    /** They match only the last part of the key: "db_pass", and not "pass_rate" or "boarding_pass". */
    private const LAST_PART_WORDS = ['pass', 'dbpass'];

    /** They match only the whole key or its last part after ".", "[" or "]": "user[code]", and not "status_code". */
    private const COMMON_WORDS = ['code', 'key', 'clave'];

    /**
     * The words of a password or a token. The other words are also usual words
     * before a colon, so the rule for "key: value" with no quotes uses only
     * these words and the words of the app.
     */
    private const STRONG_WORDS = [
        'password', 'passwd', 'pwd', 'passphrase', 'secret', 'token', 'api_key', 'apikey', 'access_key', 'accesskey',
        'private_key', 'privatekey', 'encryption_key', 'encryptionkey', 'credential',
    ];

    /** The words of a password. A password can have each character, and a token cannot. */
    private const PASSWORD_WORDS = '~password|passwd|pwd|passphrase|passcode|contrase|secret|credential~';

    /** The rules do not read a longer parent. No usual parent is longer. */
    public const MAX_PARENT = 64;

    /** The longest key that can have a usual name. The value of a longer secret name is a secret. */
    public const MAX_KEY = 256;

    private const MORE_WORDS = '~(?:backup|recovery|verification|mfa|2_?fa|two_?factor|one_?time|login|sms)_?code~';

    private const MORE_PART_WORDS = ['nip', 'clabe', 'totp'];

    private const SESSION_WORDS = [
        'senha', 'mdp', 'llave', 'firma', 'private', 'signing', 'seed', 'mnemonic', 'salt', 'reset', 'magic', 'codes',
        'backup', 'ticket', 'nonce', 'remember', 'rememberme', 'pat', 'verifier', 'assertion', 'hmac', 'recovery', 'answer',
    ];

    /**
     * The last word of the name of an object with the messages or the rules of
     * a validation. In it, a sentence under "password" tells about the password.
     */
    public const VALIDATIONS = ['errors', 'rules', 'messages', 'validation', 'failed'];

    /** The names of VALIDATIONS with messages. There, a sentence can have two words. */
    public const MESSAGES = ['errors', 'messages', 'validation'];

    /** The fields of an object "session" or "auth" that hold the secret. */
    private const HOLDER_FIELDS = ['value', 'hash', 'data', 'payload', 'basic', 'digest'];

    private const HOLDERS = [
        'session' => 'session', 'auth' => 'auth', 'sessionstore' => 'session', 'session_store' => 'session',
        'authstore' => 'auth', 'auth_store' => 'auth',
    ];

    /** The names of an object with the parameters of a query or of a form. */
    private const INPUT_PARENTS = [
        'query', 'query_string', 'querystring', 'query_params', 'search_params', 'url_params', 'form', 'form_data',
        'post_data', 'request_body', '_get', '_post', '_request',
    ];

    /**
     * The names of an object with the data of a request or of an answer. There,
     * the value of "code" tells if it is a code of one use.
     */
    private const REQUEST_PARENTS = ['post', 'get', 'input', 'params', 'payload', 'body'];

    /** The last word of the name of an object with an answer or an error. In it, each "code" is a cause. */
    private const ANSWERS = ['response', 'responses', 'error', 'errors', 'exception', 'exceptions'];

    private const REQUESTS = ['request', 'req', 'config'];

    private const TOKEN_PARENTS = ['token', 'tokens', 'jwt', 'jwts', 'oauth', 'credentials'];

    private const TOKEN_FIELDS = ['access', 'refresh'];

    /**
     * The usual words that contain a word of the rules: "author" but not
     * "authorize", "authentic" but not "authenticated", "possession", and a
     * number of tokens or of session minutes. The other parts of the key still
     * obey the rules, for example "author_token", "authorssn" and "authorspin".
     */
    private const USUAL_WORDS = 'author(?!_?i[sz])(?:(?:ship|ity|ing|ed|s)(?=(?:sig|otp|pin|sid|cvcs?|ccnumber|pass|dbpass)?(?![a-z])|cc_number))?+'
        . '|(?:token|session)s?+_?+(?:count|limit|lifetime|minutes|seconds)(?=\]|$)|authentic(?!a)|possession';

    /** Only the form of split() shows where a word ends: "secretaryName" stays, and "secretaryname" does not. */
    private const SECRETARY = 'secretar(?:y|ies|iats|iat|ias|ia|ios|io)';

    private const USUAL_IN_NORMAL = '~' . self::USUAL_WORDS . '|assess(?=id)|' . self::SECRETARY . '~D';

    private const USUAL_IN_SPLIT = '~' . self::USUAL_WORDS . '|(?<![a-z])assess(?=id)|' . self::SECRETARY . '(?![a-z])~D';

    /** The form of a key for the words: lowercase, with "_" in place of each "-" and each space. */
    public static function normal(string $key): string
    {
        return strtr(strtolower($key), '- ', '__');
    }

    /** The form of a key for the option scrub_allow. So "authProvider" and "auth-provider" are one name. */
    public static function exact(string $key): string
    {
        return str_replace(['-', '_', ' '], '', strtolower($key));
    }

    /**
     * normal() with "_" between the words of a camel case key. So "dbPass" is
     * "db_pass". With $acronyms, "DBPass" is also "db_pass", but "CVCs" is
     * "cv_cs", so a rule must read the two forms.
     */
    public static function split(string $key, bool $acronyms = true): string
    {
        if (strpbrk($key, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ') === false) {
            return self::normal($key);
        }

        return self::normal((string) preg_replace($acronyms ? '/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/' : '/(?<=[a-z0-9])(?=[A-Z])/', '_', $key));
    }

    /**
     * True when the key contains one of the words of the app.
     *
     * @param  list<string>  $words
     */
    public static function hasWord(string $key, array $words): bool
    {
        if ($words === []) {
            return false;
        }
        $normal = self::normal($key);
        $split = self::split($key);
        foreach ($words as $word) {
            if (str_contains($normal, $word) || str_contains($split, $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The default rule for a key. The parent is the key of the object that has
     * this key, or an empty text.
     *
     * @param  bool  $isInput  The key is a parameter, a header or a part of a body. There, "code" can be a code of one use. In the data that the app writes, it is often the cause of an error.
     */
    public static function rule(string $key, string $parent, bool $isInput): Secret
    {
        $parent = strlen($parent) > self::MAX_PARENT ? '' : $parent;
        $holder = $parent === '' ? null : self::holder($parent);
        if ($holder !== null) {
            if (Ascii::isDigits($key)) {
                // "auth": {"0": "ana", "1": "hunter2"} is a list in PHP.
                return Secret::Yes;
            }
            $name = strtolower(self::onlyWord($key));
            if (in_array($name, self::HOLDER_FIELDS, true) || ($holder === 'session' && $name === 'id')) {
                return Secret::NotObject;
            }
        }
        $isHinted = preg_match(self::HINT, $key) === 1;
        $rule = $isHinted ? self::defaultRule($key, $parent) : Secret::No;
        if ($isHinted && $rule !== Secret::Yes && self::hasMoreWord($key)) {
            $rule = Secret::Yes;
        }
        if ($rule === Secret::Yes && strlen($key) > self::MAX_KEY) {
            return $rule;
        }

        return match (true) {
            $rule === Secret::Yes && (self::isUnder($key, $parent, self::VALIDATIONS) || Usual::of($key) !== null) => Secret::Unclear,
            $rule === Secret::Yes && self::holder($key) !== null => Secret::NotObject,
            $rule === Secret::Common && self::isCodeOrKey($key) => self::codeRule($key, $parent, $isInput),
            $rule === Secret::No && $parent !== '' && self::isTokenField($key, $parent) => Secret::Unclear,
            default => $rule,
        };
    }

    private static function codeRule(string $key, string $parent, bool $isInput): Secret
    {
        $name = self::withParent($key, $parent);

        return match (true) {
            $name !== null && self::isSecret($name) => Secret::Yes,
            $isInput => Secret::Common,
            self::isCode($key) && self::isRequest($parent) => Secret::Unclear,
            self::isInput($parent) => Secret::Common,
            default => Secret::Random,
        };
    }

    /** True for "access" and "refresh" in an object with tokens. */
    private static function isTokenField(string $key, string $parent): bool
    {
        return in_array(strtolower(self::onlyWord($key)), self::TOKEN_FIELDS, true)
            && (self::holder($parent) !== null || self::endsWithWord($parent, self::TOKEN_PARENTS));
    }

    private static function defaultRule(string $key, string $parent): Secret
    {
        $rule = self::wordsRule(self::normal($key), self::split($key));
        if ($rule === Secret::No && strpbrk($key, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ') !== false) {
            // "CVCs" is one word, and "sID" and "pIN" are also one word.
            $rule = self::wordsRule('', self::split($key, false));
            if ($rule === Secret::No) {
                $short = (string) preg_replace_callback('/(?<![A-Za-z])[a-z][A-Z]+[a-z]*(?![A-Za-z])/', static fn(array $match): string => strtolower($match[0]), $key);
                $rule = self::wordsRule('', self::split($short));
            }
        }

        return $rule === Secret::Common && self::usualIn($parent, self::normal($key)) ? Secret::No : $rule;
    }

    /** The rule for the two forms of a key. */
    private static function wordsRule(string $normal, string $split): Secret
    {
        $normal = preg_replace(self::USUAL_IN_NORMAL, '_', $normal);
        $split = preg_replace(self::USUAL_IN_SPLIT, '_', $split);
        if ($normal === null || $split === null || preg_match(self::WORDS, $normal) !== 0 || preg_match(self::WORDS, $split) !== 0) {
            // PCRE stopped at one of its limits when the result is null or false.
            return Secret::Yes;
        }
        $before = '';
        $last = '';
        foreach (explode('_', strtr($split, '.[]', '___')) as $part) {
            $word = rtrim(self::onlyWord($part), '0123456789');
            if ($word === '') {
                continue;
            }
            $one = str_ends_with($word, 's') ? substr($word, 0, -1) : $word;
            if (in_array($word, self::PART_WORDS, true)
                || ($last === 'pass' && in_array($one, ['code', 'word', 'phrase'], true)) || ($last === 'cc' && $one === 'number')) {
                return Secret::Yes;
            }
            $before = $last;
            $last = $word;
        }
        if (in_array($last, self::LAST_PART_WORDS, true) && ! ($last === 'pass' && $before === 'boarding')) {
            return Secret::Yes;
        }
        $names = self::names($split);
        $name = $names[0] ?? '';

        return in_array($name, self::COMMON_WORDS, true) && ! self::usualIn($names[1] ?? '', $name) ? Secret::Common : Secret::No;
    }

    /**
     * The parts of a key between ".", "[" and "]", with the last one first.
     *
     * @return list<string>
     */
    private static function names(string $key): array
    {
        return array_values(array_filter(array_map(self::onlyWord(...), array_reverse(explode('.', strtr($key, '[]', '..')))), static fn(string $name): bool => $name !== ''));
    }

    /** The part of a key with no symbol around it: "$pin" in PHP is "pin". */
    public static function onlyWord(string $part): string
    {
        if (Ascii::isAlnum($part) || $part === '') {
            return $part;
        }

        return preg_replace('~^[^\p{L}\p{N}]++|[^\p{L}\p{N}]++$~uD', '', $part) ?? preg_replace('~^[\x00-/:-@\[-`{-\x7F]++|[\x00-/:-@\[-`{-\x7F]++$~D', '', $part) ?? $part;
    }

    /** The key with no symbol at its end. */
    public static function withoutEnd(string $key): string
    {
        if ($key === '' || Ascii::isAlnum($key[-1])) {
            return $key;
        }

        return preg_replace('~[^\p{L}\p{N}]++$~uD', '', $key) ?? rtrim($key, "\x00..\x2F:..@[..`{..\x7F");
    }

    /**
     * True when a word of COMMON_WORDS is usual in this parent, for example
     * "code" in "country", in "errors" and in "paymentError".
     */
    private static function usualIn(string $parent, string $name): bool
    {
        if ($parent === '' || strlen($parent) > self::MAX_PARENT || ($name !== 'code' && $name !== 'key')) {
            return false;
        }

        return preg_match($name === 'code'
            ? '~(?<![a-z])(?:countr(?:y|ies)|currenc(?:y|ies)|postal|zip|errors?|status|exception)$~D'
            : '~(?<![a-z])(?:sort|cache)$~D', self::split($parent)) === 1;
    }

    private static function hasMoreWord(string $key): bool
    {
        $split = self::split($key);
        if (preg_match(self::MORE_WORDS, $split) === 1) {
            return true;
        }
        foreach (explode('_', strtr($split, '.[]', '___')) as $part) {
            if (in_array(rtrim(self::onlyWord($part), '0123456789'), self::MORE_PART_WORDS, true)) {
                return true;
            }
        }

        return false;
    }

    /** True when the full name is a secret name. */
    public static function isSecret(string $name): bool
    {
        return preg_match(self::HINT, $name) === 1 && (self::defaultRule($name, '') === Secret::Yes || self::hasMoreWord($name));
    }

    /**
     * "session" or "auth" when the full name is one of them, or a store of one of
     * them. The rules read the fields of such an object. PHP writes $_SESSION.
     */
    public static function holder(string $name): ?string
    {
        return stripos($name, 'session') === false && stripos($name, 'auth') === false ? null : self::HOLDERS[strtolower(self::onlyWord($name))] ?? null;
    }

    /** True for a name that holds a secret in a session. */
    public static function isSessionSecret(string $key): bool
    {
        // Laravel writes "remember_web_" and a SHA-1.
        $name = (string) preg_replace('~_[0-9a-f]{40}$~iD', '', substr($key, -self::MAX_PARENT));
        $name = (string) preg_replace('~[^A-Za-z]++$~D', '', $name);
        foreach (['me', 'web'] as $word) {
            if (self::endsWithWord($name, [$word])) {
                // "remember_me" and "rememberMe"
                return self::endsWithWord(substr($name, 0, -strlen($word)), ['remember']);
            }
        }

        return self::endsWithWord($name, self::SESSION_WORDS);
    }

    /** Tells if the object with this name is in an answer. Null tells that the name does not change it. */
    public static function answers(string $name): ?bool
    {
        return match (true) {
            self::endsWithWord($name, self::ANSWERS) => true,
            self::endsWithWord($name, self::REQUESTS) => false,
            default => null,
        };
    }

    /**
     * True when the last word of the name is one of the words: "response" in
     * "apiResponse".
     *
     * @param  list<string>  $words
     */
    public static function endsWithWord(string $name, array $words): bool
    {
        if ($name === '' || strlen($name) > self::MAX_PARENT) {
            return false;
        }

        return preg_match('~([a-z]+)[^a-z]*$~D', self::split($name), $match) === 1 && in_array($match[1], $words, true);
    }

    /**
     * True for a key in an object with one of the names: "password" and
     * "password.required" in "errors", and "errors.password".
     *
     * @param  list<string>  $names
     */
    public static function isUnder(string $key, string $parent, array $names): bool
    {
        if (self::endsWithWord($parent, $names)) {
            return true;
        }
        if (strpbrk($key, '.[]') === false) {
            return false;
        }
        $parts = array_values(array_filter(explode('.', strtr($key, '[]', '..')), static fn(string $part): bool => $part !== ''));

        return count($parts) > 1 && self::endsWithWord($parts[count($parts) - 2], $names);
    }

    /** True for the names "code" and "key", also as the last part of a key. */
    public static function isCodeOrKey(string $key): bool
    {
        return preg_match('~(?:code|key)[^a-z0-9]*$~iD', $key) === 1 && in_array(strtolower(self::names($key)[0] ?? ''), ['code', 'key'], true);
    }

    /** True for the name of an id, for example "payment_intent_id" and "orderId". */
    public static function isId(string $key): bool
    {
        return self::endsWithWord($key, ['id', 'ids']);
    }

    public static function isCode(string $key): bool
    {
        return preg_match('~code[^a-z0-9]*$~iD', $key) === 1 && strtolower(self::names($key)[0] ?? '') === 'code';
    }

    /** The name of the parent and the last part of the key: "api_key" for "key" in "api", and for "api.key". */
    private static function withParent(string $key, string $parent): ?string
    {
        $names = self::names($key);
        $before = $names[1] ?? self::names($parent)[0] ?? '';

        return $names === [] || $before === '' || strlen($before) > self::MAX_PARENT ? null : $before . '_' . $names[0];
    }

    /** True for the name of an object with the parameters of a query or a form. */
    public static function isInput(string $parent): bool
    {
        $name = self::parentName($parent);

        return in_array($name, self::INPUT_PARENTS, true) || str_ends_with($name, '_query');
    }

    /** True for the name of an object with the data of a request. */
    public static function isRequest(string $parent): bool
    {
        return self::isInput($parent) || in_array(self::parentName($parent), self::REQUEST_PARENTS, true);
    }

    /** The last part of the name of an object: "body" in "request.body". */
    private static function parentName(string $parent): string
    {
        if ($parent === '' || strlen($parent) > self::MAX_PARENT) {
            return '';
        }
        $names = explode('.', strtr(self::withoutEnd(self::split($parent)), '[]$', '...'));

        return end($names);
    }

    /** True for the name of the number of a phone. It can pass the check of a card. */
    public static function isPhoneId(string $name): bool
    {
        return stripos($name, 'imei') !== false && strlen($name) <= self::MAX_PARENT && preg_match('~(?<![a-z])imei(?![a-z])~', self::split($name)) === 1;
    }

    /**
     * True when the key ends with a word of STRONG_WORDS or of the app.
     *
     * @param  list<string>  $words
     */
    public static function isStrong(string $key, array $words): bool
    {
        $normal = self::normal($key);
        $end = str_ends_with($normal, 's') ? substr($normal, 0, -1) : $normal;
        foreach ([...self::STRONG_WORDS, ...$words] as $word) {
            if (str_ends_with($normal, $word) || str_ends_with($end, $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the key contains a word of STRONG_WORDS or of the app.
     *
     * @param  list<string>  $words
     */
    public static function hasStrong(string $key, array $words): bool
    {
        $normal = self::normal($key);
        foreach ([...self::STRONG_WORDS, ...$words] as $word) {
            if (str_contains($normal, $word)) {
                return true;
            }
        }

        return false;
    }

    /** True for the name of a password. */
    public static function isPassword(string $key): bool
    {
        return preg_match(self::PASSWORD_WORDS, self::normal($key)) !== 0 || self::endsWithWord($key, self::LAST_PART_WORDS);
    }
}
