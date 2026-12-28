<?php

declare(strict_types=1);

namespace Mothtrap;

/**
 * Removes secrets before the event leaves the app. The key rules are the
 * default PII rules of the Mothtrap server (docs/event-model.md, "PII
 * rules"), so the SDK and the server agree:
 *
 * - The value of a sensitive key becomes [Filtered]. The key stays.
 * - A card number that passes the Luhn check becomes [Filtered].
 * - A sensitive query parameter in a URL becomes key=[Filtered].
 *
 * The SDK adds more rules that the server does not have yet (audit P1, P3
 * and P4). README.md, "Privacy defaults", lists them:
 *
 * - More key words: SDK_WORDS, PART_WORDS, EDGE_WORDS and KEY_WORDS.
 * - Usual words that are not sensitive: NORMAL_WORDS and NORMAL_PARENTS.
 * - Value patterns for free text (VALUE_PATTERNS and the key=value rule).
 * - The values of command options with a sensitive name (CommandLine).
 * - Token-like parts of a URL path.
 */
final class Scrubber
{
    public const FILTERED = '[Filtered]';

    /**
     * Goes in place of a whole text when PCRE stops at one of its limits,
     * for example pcre.backtrack_limit. The text can still have a secret.
     */
    public const NOT_SCRUBBED = '[Filtered: the SDK could not scrub this text]';

    private const MAX_CACHED_KEYS = 1000;

    /** The parents that filterJson() remembers. json_decode() has the same limit. */
    private const MAX_JSON_DEPTH = 512;

    /**
     * JSON text can write a backslash as \u005c. PHP writes it as \\, and in
     * JSON strings in JSON strings this text becomes two times longer at each
     * level. A string that becomes this many times longer is [Filtered].
     */
    private const MAX_JSON_GROWTH = 4;

    /**
     * Goes before a key that filterJson() keeps because of its parent. So the
     * text rules, which do not know the parent, do not read the key. JSON text
     * does not escape this character, so it also works in JSON in JSON.
     */
    private const KEPT = "\x7F";

    /** The words of the server. A key that contains one of them is sensitive. */
    public const DEFAULT_WORDS = [
        'password', 'passwd', 'pwd', 'secret', 'token', 'api_key', 'apikey', 'access_key',
        'auth', 'credentials', 'cookie', 'session', 'csrf', 'xsrf', 'private_key',
        'client_secret', 'credit_card', 'card_number', 'cvv',
    ];

    /** The words of the SDK only. A key that contains one of them is sensitive. */
    public const SDK_WORDS = [
        'signature', 'jwt', 'bearer', 'sessid', 'passphrase', 'credential',
        'encryption_key', 'license_key', 'recovery_code', 'access_code', 'security_code',
        'verification_code', 'contrase', 'passcode', 'otpcode',
        'accesskey', 'privatekey', 'encryptionkey', 'licensekey', 'creditcard', 'cardnumber',
        'accesscode', 'securitycode', 'verificationcode', 'recoverycode',
    ];

    /**
     * Usual words that contain a word of the rules: "author", but not
     * "authorize" or "author_ization", and a number of tokens or of session
     * minutes. Also "authentic" and "possession". The other parts of the key
     * still obey the rules, for example "author_token", "authorssn",
     * "authorspin" and "posSession".
     */
    private const NORMAL_WORDS = '~author(?![_\s-]?i[sz])(?:(?:s|ed|ing|ity|ship)(?:(?![a-z])|(?=(?:sig|otp|pin|sid|cvcs?|cc_?number|(?:db)?pass)\d*(?![a-z]))))?'
        . '|(?:token|session)s?_?(?:count|limit|lifetime|minutes|seconds)(?=\]|$)'
        . '|authentic(?!a)|possession~D';

    /**
     * More usual words: the secretary of an office, in English and Spanish, and
     * "assessId". The first rule reads the key with no split. The second rule
     * reads the split key, and there the word needs a border. So "secretaryName"
     * stays, and "secretaryname" and "atlassessid" do not.
     */
    private const GLUED_WORDS = '~secretar(?:y|ies|iats?|ias?|ios?)|assess(?=id)~';

    private const BORDER_WORDS = '~secretar(?:y|ies|iats?|ias?|ios?)(?![a-z])|(?<![a-z])assess(?=id)~';

    /**
     * Short words. They match only a whole part of the key. The parts are
     * split at "_", ".", "[" and "]". So "otp_code" matches and "footprint"
     * does not. A part can end with a number, for example "pin2".
     */
    public const PART_WORDS = ['sig', 'otp', 'pin', 'sid', 'cvc', 'cvcs', 'ccnumber'];

    /**
     * These words match at the start of a part, split as for PART_WORDS, and
     * after other letters when "url", "enc", "id" or no vowel follows. So
     * "ssnLast4", "userssn" and "mysqldsnurl" match. "className" and
     * "goodsnumber" do not match: a word with "n" starts after the "s".
     */
    public const EDGE_WORDS = ['ssn', 'dsn'];

    private const EDGE_PATTERN = '~(?:^|[_.\[\]])[sd]sn|[sd]sn(?:url|enc|id|[^aeiou]|$)~';

    /**
     * Short words that match only the last part of the key, split as for
     * PART_WORDS. So "db_pass" matches, and "pass_rate" does not.
     * "boarding_pass" does not match.
     */
    public const LAST_PART_WORDS = ['pass', 'dbpass'];

    /**
     * Two parts, one after the other. So "cc_number" and "cc[number]" match, and
     * "acc_number" and "compass_code" do not.
     */
    private const PART_PAIRS = '~_(?:pass_(?:code|word|phrase)|cc_number)s?\d*_~';

    /**
     * scrubStart() reads this many more characters than the cut keeps. A secret
     * can have its end there.
     */
    private const CUT_MARGIN = 1024;

    /**
     * A name and a quoted value with no end. The groups are: the text before
     * the value, the name and the value.
     */
    private const OPEN_VALUE = '~((?<![A-Za-z0-9_.\-\[\]])["\']?([A-Za-z_][A-Za-z0-9_.\-\[\]]*+)["\']?\s*+(?:=>|[=:])\s*+)("(?:[^"\\\\]++|\\\\.)*+\\\\?|\'(?:[^\'\\\\]++|\\\\.)*+\\\\?)$~sD';

    /**
     * Very common words. They match only the whole key or its last part
     * after "." or "[". So "user[code]" matches and "status_code" does not.
     */
    public const KEY_WORDS = ['code', 'key', 'clave'];

    /**
     * With one of these words before it, a word of KEY_WORDS is not sensitive,
     * for example "country[code]", "sort.key", and "code" inside "errors".
     */
    private const NORMAL_PARENTS = [
        'code' => ['country', 'countries', 'currency', 'currencies', 'postal', 'zip', 'error', 'errors', 'status', 'exception'],
        'key' => ['sort', 'cache'],
    ];

    /**
     * The words of a password or a token. The names in KEY_WORDS and names
     * such as "session" are also normal words in a text, so the rule for
     * "=>", TAG_PATTERN and $colonPattern use only these words and the words of
     * the app.
     */
    public const STRONG_WORDS = [
        'password', 'passwd', 'pwd', 'passphrase', 'secret', 'token', 'api_key', 'apikey',
        'access_key', 'private_key', 'encryption_key', 'credential',
    ];

    /**
     * The value patterns for free text, in their order. Each match becomes
     * the replacement.
     */
    public const VALUE_PATTERNS = [
        // The password in the user info of a URL: scheme://user:password@host.
        '~\b([a-z][a-z0-9+.\-]*://[^\s/:@]*):[^\s/@]+@~i' => '$1:' . self::FILTERED . '@',
        // The same password when JSON escaped the slashes one or more times.
        '~(?<=[a-z0-9+.\-])(:\\\\++/\\\\++/[^\s/:@"]*+):[^\s/@]++@~i' => '$1:' . self::FILTERED . '@',
        // A Mothtrap key: mts_ and mtp_, or rbs_ and rbp_ from before the rename.
        '~\b(?:mt|rb)[sp]_[0-9a-f]{32}\b~' => self::FILTERED,
        // A JSON Web Token: two base64url parts that start with {" and a signature.
        '~\beyJ[A-Za-z0-9_\-]+\.eyJ[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]*~' => self::FILTERED,
        // A bearer token of 8 or more characters with a digit or a symbol.
        '~\b(bearer)\s+(?=[A-Za-z0-9._\~+/=|\-]*[0-9._\~+/=|\-])[A-Za-z0-9._\~+/=|\-]{8,}~i' => '$1 ' . self::FILTERED,
        // A bcrypt hash.
        '~\$2[abxy]?\$\d{2}\$[./A-Za-z0-9]{22,}~' => self::FILTERED,
        // An Argon2 hash.
        '~\$argon2(?:id|i|d)\$[A-Za-z0-9=,$./+]+~' => self::FILTERED,
        // The id of an AWS access key.
        '~\b(?:AKIA|ASIA)[A-Z0-9]{16}\b~' => self::FILTERED,
        // A secret or restricted key of Stripe, and its webhook secret.
        '~\b(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{10,}~' => self::FILTERED,
        '~\bwhsec_[A-Za-z0-9+/=]{16,}~' => self::FILTERED,
        // The tokens of GitHub.
        '~\bgh[pousr]_[A-Za-z0-9]{36,}~' => self::FILTERED,
        '~\bgithub_pat_[A-Za-z0-9_]{22,}~' => self::FILTERED,
        // The tokens of Slack.
        '~\bxox[abeoprs]-[A-Za-z0-9\-]{10,}~' => self::FILTERED,
        '~\bxapp-[0-9]-[A-Za-z0-9\-]{10,}~' => self::FILTERED,
        // The keys of OpenAI and Anthropic.
        '~\bsk-(?:(?:proj|ant|svcacct|admin)-[A-Za-z0-9_\-]{20,}|[A-Za-z0-9]{32,})~' => self::FILTERED,
        // A Google API key.
        '~\bAIza[0-9A-Za-z_\-]{35}~' => self::FILTERED,
        // A Laravel key of 32 or 16 bytes.
        '~\bbase64:(?:[A-Za-z0-9+/]{43}=|[A-Za-z0-9+/]{22}==)~' => self::FILTERED,
        // A private key in PEM form, also when its end is cut.
        self::PEM_PATTERN => self::FILTERED,
    ];

    private const PEM_PATTERN = '~-----BEGIN ' . self::PEM_NAME . '-----(?:' . self::PEM_BODY . '-----END ' . self::PEM_NAME . '-----'
        . '|(?:\s|\\\\[nr])*+[A-Za-z0-9+/=]{16}' . self::PEM_BODY . ')~';

    private const PEM_NAME = '(?:(?!PRIVATE KEY)[A-Z0-9 ])*+PRIVATE KEY(?: BLOCK)?';

    private const PEM_BODY = '(?:[^\-]++|-(?!----(?:END|BEGIN) ))*+';

    /**
     * The text that each pattern of VALUE_PATTERNS needs, in the same order.
     * A search for this text is much faster than the pattern.
     */
    private const VALUE_NEEDLES = [
        '://', ':\\', '_', 'eyJ', 'bearer', '$2', '$argon2', 'IA', 'k_', 'whsec_', 'gh', 'github_pat_',
        'xox', 'xapp-', 'sk-', 'AIza', 'base64:', 'PRIVATE KEY',
    ];

    /**
     * An email address. It runs after the key=value rule. A match can start
     * only at the start of a run of name characters, or at the end of the last
     * match (\G). So the pattern reads a long run one time.
     */
    public const EMAIL_PATTERN = '~(?:\G|(?<![A-Za-z0-9._%+\-]))[A-Za-z0-9._%+\-]++@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,}~';

    /** An email address in a URL-encoded text. */
    public const ENCODED_EMAIL_PATTERN = '~(?<![A-Za-z0-9._%+\-])(?:[A-Za-z0-9._+\-]|%(?!40))++%40[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,}~';

    /** Basic and base64 text. It is a secret when the text decodes to user:password. */
    private const BASIC_PATTERN = '~\b(basic\s++)([A-Za-z0-9+/]{2,}+={0,2})~i';

    /**
     * 'name' => 'value' as in PHP code, and <name>value</name>. The value of a
     * name with a word of STRONG_WORDS becomes [Filtered]. The groups are: the
     * text before the name, the name, the text before the value, the value and
     * the text after the value. The array has the text that each pattern needs.
     */
    private const STRONG_PATTERNS = [
        '=>' => '~((["\']))([A-Za-z_][A-Za-z0-9_.\-]*+)(\2\s*+=>\s*+(["\']))((?:(?!\5)[^\\\\]|\\\\.)++)(\5)~s',
        '</' => '~(<())([A-Za-z_][A-Za-z0-9_.:\-]*+)((?:\s[^<>]*+)?>())([^<]++)(</\3\s*+>)~',
    ];

    /**
     * key=value with no space, key = 'value' with a quoted value, and
     * "key": value with a quoted key. The value of a sensitive key becomes
     * [Filtered].
     */
    private const KEY_VALUE_PATTERN = '~(?<![A-Za-z0-9_.\-\[\]])(["\']?)([A-Za-z_][A-Za-z0-9_.\-\[\]]*+)\1'
        . '(?:(\s*+[=:]\s*+)("(?:[^"\\\\]++|\\\\.)*+"|\'(?:[^\'\\\\]++|\\\\.)*+\')|(=)([^\s&,;\'"()<>{}\[\]]++))~';

    /**
     * The start of a key with a value, in a value of another key. It has the
     * forms of KEY_VALUE_PATTERN and 'key' => 'value'. In JSON text in a text,
     * each quote has backslashes before it. The groups are: the quote of the
     * key, the key, the text before the value and the quote of the value.
     */
    private const PAIR_PATTERN = '~(?|(?<!\\\\)(\\\\++["\'])|(["\'])|(?<![A-Za-z0-9_.\-\[\]])())([A-Za-z_][A-Za-z0-9_.\-\[\]]*+)\1'
        . '(?:(\s*+(?:=>|[=:])\s*+)(\\\\*+["\'])|(=)(?=[^\s&,;\'"()<>{}\[\]]))~';

    /**
     * scrubKeyValues() puts one of these characters for each backslash of a
     * value such as \"x\". A secret can come after it, and scrubEscapedValues()
     * filters it when all the other rules are complete.
     */
    private const BACKSLASH = "\x1C";

    private const MAX_VALUE_DEPTH = 4;

    /** These characters end a value with no quotes. */
    private const VALUE_END = " \t\n\v\f\r&,;'\"()<>{}[]";

    /**
     * The rules of a form and the casts of a model, for example
     * 'password' => 'required|min:8'. The source lines of a frame have them.
     */
    private const FIELD_RULE = '(?:required|nullable|sometimes|bail|present|filled|string|confirmed|current_password|hashed|encrypted|integer|numeric|array|boolean'
        . '|(?:min|max|size|digits|between|digits_between):[\d,]{1,12}|(?:required_(?:if|unless|with|without)|same|different|exists|unique):[a-z_.,]{1,64})';

    private const FIELD_RULES = '~^' . self::FIELD_RULE . '(?:\|' . self::FIELD_RULE . ')*+$~D';

    /**
     * The digits of a card in the data of a user. A phone number can also pass
     * the check of a card number. A phone number with "+" stays, and a number
     * of 13 digits is a card only when it starts with 4.
     */
    private const USER_CARD_PATTERN = '/\+\d(?:[ -]?\d){6,14}(?![ -]?\d)(*SKIP)(*FAIL)|(?:\d(?=(?:[ -]?\d){13})|4)(?:[ -]?\d){12,18}/';

    private const UUID_PATTERN = '~(?<![0-9a-z])([0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12})(?![0-9a-z])~i';

    /** @var list<string> */
    private array $extraWords;

    /** @var array<string, true> The names of scrub_allow, with no "-" and "_". */
    private array $allowed;

    /** @var list<string> */
    private array $strongWords;

    /**
     * "password: value" with no quotes is often prose. So the name must end with
     * a word of STRONG_WORDS, and the value must have 6 or more characters with
     * a letter and a digit. A token needs 16 or more characters, because
     * a parser writes "unexpected token: name1".
     */
    private ?string $colonPattern = null;

    /** @var array<string, bool> */
    private array $sensitive = [];

    /** True for the user of an event. See forUser(). */
    private bool $isForUser = false;

    /**
     * @param  list<string>  $extraWords  More words of the app.
     * @param  list<string>  $allowed  The keys that the default key rules do not filter. The text rules still apply to their values.
     */
    public function __construct(array $extraWords = [], array $allowed = [])
    {
        $this->extraWords = array_map(self::normalizeKey(...), $extraWords);
        $this->allowed = array_fill_keys(array_map(self::exactName(...), $allowed), true);
        $this->strongWords = array_values(array_filter(array_unique([...self::STRONG_WORDS, ...$this->extraWords]), static fn(string $word): bool => $word !== ''));
    }

    /**
     * A scrubber for the user of an event. The app chose to send this user, so
     * a bare email address and a phone number stay. All the rules for
     * credentials apply, also to the login in a URL.
     *
     * @internal
     */
    public function forUser(): self
    {
        $scrubber = clone $this;
        $scrubber->isForUser = true;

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
        return ctype_digit($id) ? $id : $this->scrubLast($this->scrubValues($id));
    }

    private static function exactName(string $key): string
    {
        return str_replace(['-', '_'], '', strtolower($key));
    }

    public static function normalizeKey(string $key): string
    {
        return str_replace(['-', ' '], '_', strtolower($key));
    }

    /**
     * @param  string  $parent  The key of the object that has this key.
     */
    public function isSensitive(string $key, string $parent = ''): bool
    {
        return $this->isSensitiveKey($key) && ($parent === '' || ! self::isNormalIn($parent, strtolower($key)) || $this->isExtra($key));
    }

    private static function isNormalIn(string $parent, string $key): bool
    {
        $words = self::NORMAL_PARENTS[$key] ?? null;
        // The last word of the parent, for example "error" in "paymentError".
        return $words !== null && preg_match('/[a-z]+$/', self::splitKey($parent), $match) === 1 && in_array($match[0], $words, true);
    }

    private function isSensitiveKey(string $key): bool
    {
        if (isset($this->sensitive[$key])) {
            return $this->sensitive[$key];
        }
        $sensitive = $this->matchesRule($key);
        if (strlen($key) <= 100) {
            if (count($this->sensitive) >= self::MAX_CACHED_KEYS) {
                $this->sensitive = [];
            }
            $this->sensitive[$key] = $sensitive;
        }

        return $sensitive;
    }

    /**
     * The words of "dbPass", "DBPass" and "accessKey" are "db_pass", "db_pass"
     * and "access_key".
     *
     * @internal
     *
     * @param  bool  $acronyms  false keeps "CVCs" and "IPs" as one word. Then "DBPass" is also one word, so a rule must read the two forms.
     */
    public static function splitKey(string $key, bool $acronyms = true): string
    {
        return self::normalizeKey((string) preg_replace($acronyms ? '/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/' : '/(?<=[a-z0-9])(?=[A-Z])/', '_', $key));
    }

    private function isExtra(string $key): bool
    {
        $normal = self::normalizeKey($key);
        $split = self::splitKey($key);
        foreach ($this->extraWords as $word) {
            if (str_contains($normal, $word) || str_contains($split, $word)) {
                return true;
            }
        }

        return false;
    }

    private function matchesRule(string $key): bool
    {
        if ($this->isExtra($key)) {
            return true;
        }
        if (isset($this->allowed[self::exactName($key)])) {
            return false;
        }
        // "sID" and "pIN" are one word.
        $short = (string) preg_replace_callback('/(?<![A-Za-z])[a-z][A-Z]+[a-z]*(?![A-Za-z])/', static fn(array $match): string => strtolower($match[0]), $key);
        if ($short !== $key && $this->matchesWords($short, self::splitKey($short))) {
            return true;
        }
        if (preg_match('/[A-Z]{2}[a-z]/', $key) === 1 && $this->matchesWords($key, self::splitKey($key, false))) {
            return true;
        }

        return $this->matchesWords($key, self::splitKey($key));
    }

    private function matchesWords(string $key, string $split): bool
    {
        $normal = preg_replace([self::NORMAL_WORDS, self::GLUED_WORDS], '_', self::normalizeKey($key));
        $split = preg_replace([self::NORMAL_WORDS, self::BORDER_WORDS], '_', $split);
        $parts = preg_split('/[_.\[\]]+/', (string) $split, -1, PREG_SPLIT_NO_EMPTY);
        $names = preg_split('/[.\[\]]+/', (string) $split, -1, PREG_SPLIT_NO_EMPTY);
        if ($normal === null || $split === null || $parts === false || $names === false) {
            // PCRE stopped. The key can be sensitive.
            return true;
        }
        foreach ([...self::DEFAULT_WORDS, ...self::SDK_WORDS] as $word) {
            if (str_contains($normal, $word) || str_contains($split, $word)) {
                return true;
            }
        }
        if (preg_match(self::EDGE_PATTERN, $normal) !== 0 || preg_match(self::EDGE_PATTERN, $split) !== 0
            || preg_match(self::PART_PAIRS, '_' . implode('_', $parts) . '_') !== 0) {
            return true;
        }
        $parts = array_filter(array_map(static fn(string $part): string => rtrim($part, '0123456789'), $parts), static fn(string $part): bool => $part !== '');
        $last = (string) array_pop($parts);
        if (array_intersect([...$parts, $last], self::PART_WORDS) !== []
            || (in_array($last, self::LAST_PART_WORDS, true) && ! ($last === 'pass' && end($parts) === 'boarding'))) {
            return true;
        }
        $name = (string) array_pop($names);

        return in_array($name, self::KEY_WORDS, true) && ! self::isNormalIn((string) end($names), $name);
    }

    /**
     * Scrubs a URL: the card numbers in all its parts, the password of the
     * user info, the token-like parts of the path and the query string. The
     * other text of the fragment stays.
     */
    public function scrubUrl(string $url): string
    {
        $url = $this->scrubCardNumbers(WebhookUrls::filter($url) ?? self::NOT_SCRUBBED);
        $fragment = '';
        $hash = strpos($url, '#');
        if ($hash !== false) {
            $fragment = substr($url, $hash);
            $url = substr($url, 0, $hash);
        }
        $query = null;
        $position = strpos($url, '?');
        if ($position !== false) {
            $query = substr($url, $position + 1);
            $url = substr($url, 0, $position);
        }
        $url = $this->scrubLast($this->scrubPath($this->scrubValues($url)));

        return $url . ($query === null ? '' : '?' . $this->scrubQueryString($query)) . $fragment;
    }

    /**
     * Applies the key rules to the keys and the text rules to the values of
     * k=v pairs joined by "&". A value that has a secret becomes [Filtered].
     */
    public function scrubQueryString(string $query): string
    {
        $query = WebhookUrls::filter($query) ?? self::NOT_SCRUBBED;
        $pairs = $query === '' ? [] : explode('&', $query);
        foreach ($pairs as $index => $pair) {
            $parts = explode('=', $pair, 2);
            if ($this->isSensitive(urldecode($parts[0]))) {
                $pairs[$index] = $parts[0] . '=' . self::FILTERED;
            } elseif (isset($parts[1])) {
                $value = urldecode($parts[1]);
                if ($this->scrubText($value) !== $value) {
                    $pairs[$index] = $parts[0] . '=' . self::FILTERED;
                }
            }
        }

        return implode('&', $pairs);
    }

    /**
     * A path part becomes [Filtered] when it looks like a token: 32 or more
     * characters of [A-Za-z0-9_-] with a digit, three or fewer "-" and "_",
     * and not a UUID. A shorter token stays. Text rules apply to each part.
     */
    public function scrubPath(string $url): string
    {
        $start = 0;
        if (preg_match('~^[a-z][a-z0-9+.\-]*://[^/]*~i', $url, $match) === 1) {
            $start = strlen($match[0]);
        }
        $parts = explode('/', substr($url, $start));
        foreach ($parts as $index => $part) {
            $parts[$index] = self::isTokenLike($part) ? self::FILTERED : $this->scrubText($part);
        }

        return substr($url, 0, $start) . implode('/', $parts);
    }

    private static function isTokenLike(string $part): bool
    {
        return strlen($part) >= 32
            && preg_match('/^[A-Za-z0-9_\-]+$/', $part) !== 0
            && strpbrk($part, '0123456789') !== false
            && substr_count($part, '-') + substr_count($part, '_') <= 3
            && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $part) !== 1;
    }

    /**
     * Applies the text rules to free text, for example an exception message:
     * the value patterns, the key=value rule, the rule for command options, the
     * email rule and the card rule.
     */
    public function scrubText(string $text): string
    {
        if ($text === '') {
            return $text;
        }

        return $this->scrubLast($this->scrubCardNumbers($this->scrubValues($text)));
    }

    /**
     * The rules that need the result of all the other rules.
     */
    private function scrubLast(string $text): string
    {
        return $this->scrubInnerValues(self::scrubEscapedValues($text));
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
        $isWhole = strlen($start) === strlen($text);
        $isJson = self::isJsonLike($start);
        $start = $isJson ? $this->filterJson($start, '', self::KEPT) : $start;
        $start = $this->scrubCardNumbers($this->scrubValues($start));
        if (! $isWhole) {
            $start = $this->scrubEnd($start);
        }

        $start = $this->scrubLast($start);

        return $isJson ? str_replace('"' . self::KEPT, '"', $start) : $start;
    }

    /**
     * Removes the last characters of a text that is cut, and a secret with no end.
     */
    private function scrubEnd(string $start): string
    {
        $start = preg_replace_callback(
            self::OPEN_VALUE,
            fn(array $match): string => $this->isSensitive($match[2]) ? $match[1] . self::FILTERED : $match[0],
            $start,
        ) ?? self::NOT_SCRUBBED;
        // The end can have a part of a secret, for example of an email address.
        $size = max(0, strlen($start) - self::CUT_MARGIN);
        // But the text up to the last [Filtered] has no open secret.
        foreach ([self::FILTERED, self::NOT_SCRUBBED] as $mark) {
            $last = strrpos($start, $mark);
            $size = $last === false ? $size : max($size, $last + strlen($mark));
        }

        return function_exists('mb_strcut') ? mb_strcut($start, 0, $size, 'UTF-8') : substr($start, 0, $size);
    }

    /**
     * Applies the key rules to the keys and the text rules to the strings,
     * at all depths. A string with JSON text, for example a JSON column of a
     * model, also gets the key rules on its keys.
     *
     * @param  string  $parent  The key that has this value.
     */
    public function scrubDeep(mixed $value, string $parent = ''): mixed
    {
        if (is_string($value)) {
            return self::isJsonLike($value) ? $this->scrubJson($value, $parent) : $this->scrubText($value);
        }
        if (! is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = match (true) {
                is_string($key) && $this->isSensitive($key, $parent) => self::FILTERED,
                is_string($item) || is_array($item) => $this->scrubDeep($item, is_string($key) ? $key : $parent),
                $this->isForUser && is_int($item) && $this->scrubCardNumbers((string) $item) === self::FILTERED => self::FILTERED,
                default => $item,
            };
        }

        return $value;
    }

    /**
     * Does the work of scrubDeep(), but a text with one of these names gets
     * the URL rules. The key rules win: the value of a sensitive key is
     * always [Filtered].
     *
     * @param  array<mixed>  $values
     * @param  list<string>  $urls  The names in lowercase.
     * @return array<mixed>
     */
    public function scrubWithUrls(array $values, array $urls): array
    {
        foreach ($values as $key => $value) {
            $values[$key] = match (true) {
                is_string($key) && $this->isSensitive($key) => self::FILTERED,
                is_string($value) && in_array(strtolower((string) $key), $urls, true) => $this->scrubUrl($value),
                default => $this->scrubDeep($value, (string) $key),
            };
        }

        return $values;
    }

    /**
     * Scrubs a request body that is a string, with the rules of the server
     * for a body string. JSON text, also cut JSON text, gets the key rules
     * on its keys. A form body or k=v pairs get the query rules. The text
     * rules apply after that.
     */
    public function scrubBody(string $body, bool $form = false): string
    {
        $trimmed = ltrim($body);
        if (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[')) {
            $decoded = json_decode($body, true);
            if (is_array($decoded)) {
                // The rules for the text also read the keys, the numbers, and a
                // private key in several strings.
                return $this->scrubJson((string) json_encode($this->scrubDeep($decoded), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            }

            return $this->scrubJson($body);
        }
        if ($form || self::isPairs($body)) {
            return $this->scrubQueryString($body);
        }

        return $this->scrubText($body);
    }

    /**
     * Applies the key rules to JSON text, also when it does not parse. Each
     * "key": value with a sensitive key gets "key": "[Filtered]". The value
     * can end at the end of the text. This is filter_json_keys of the server,
     * with two more rules: a string that has JSON text gets the same rules,
     * and the parent of a key counts as in scrubDeep().
     *
     * @param  string  $parent  The key that has this text.
     */
    public function filterJsonKeys(string $text, string $parent = ''): string
    {
        return $this->filterJson($text, $parent, '');
    }

    private function scrubJson(string $text, string $parent = ''): string
    {
        $filtered = $this->filterJson($text, $parent, self::KEPT);
        $scrubbed = $this->scrubText($filtered);

        return str_contains($filtered, '"' . self::KEPT) ? str_replace('"' . self::KEPT, '"', $scrubbed) : $scrubbed;
    }

    /**
     * @param  string  $mark  Goes before each key that only its parent keeps.
     */
    private function filterJson(string $text, string $parent, string $mark): string
    {
        $length = strlen($text);
        $out = '';
        $copied = 0;
        $index = 0;
        // The key that has the current object or list, and the last key in it.
        // A list gives its own key to its items.
        $outer = [];
        $tooDeep = 0;
        $last = $parent;
        while (true) {
            $index += strcspn($text, '"{}[]', $index);
            if ($index >= $length) {
                break;
            }
            $byte = $text[$index];
            if ($byte === '{' || $byte === '[') {
                if (count($outer) < self::MAX_JSON_DEPTH) {
                    $outer[] = $parent;
                    $parent = $last;
                } else {
                    $tooDeep++;
                }
                $index++;

                continue;
            }
            if ($byte !== '"') {
                if ($tooDeep > 0) {
                    $tooDeep--;
                } else {
                    $parent = $last = array_pop($outer) ?? $parent;
                }
                $index++;

                continue;
            }
            $keyEnd = self::jsonStringEnd($text, $index);
            $colon = self::skipSpace($text, $keyEnd);
            if (($text[$colon] ?? '') !== ':') {
                $string = substr($text, $index, $keyEnd - $index);
                $filtered = $this->filterJsonString($string, $last, $mark);
                if ($filtered !== $string) {
                    $out .= substr($text, $copied, $index - $copied) . $filtered;
                    $copied = $keyEnd;
                }
                $index = $keyEnd;

                continue;
            }
            $quoted = substr($text, $index, $keyEnd - $index);
            $key = json_decode($quoted);
            $key = is_string($key) ? $key : trim($quoted, '"');
            if (! $this->isSensitive($key, $parent)) {
                if ($mark !== '' && $parent !== '' && $this->isSensitiveKey($key)) {
                    $out .= substr($text, $copied, $index + 1 - $copied) . $mark;
                    $copied = $index + 1;
                }
                // PHP makes a number of the key "5", and scrubDeep() reads
                // such a key as the position in a list.
                $last = (string) (int) $key === $key ? $parent : $key;
                $index = $colon + 1;

                continue;
            }
            $valueStart = self::skipSpace($text, $colon + 1);
            $valueEnd = self::jsonValueEnd($text, $valueStart);
            $out .= substr($text, $copied, $valueStart - $copied) . '"' . self::FILTERED . '"';
            $copied = $valueEnd;
            $index = max($valueEnd, $valueStart + 1);
        }

        return $copied === 0 ? $text : $out . substr($text, $copied);
    }

    /**
     * Filters the JSON text in one JSON string. The string has its quotes, but
     * the last one is absent when the text is cut.
     */
    private function filterJsonString(string $string, string $parent, string $mark): string
    {
        // JSON text with a key has quotes, and they have a backslash here.
        if (! str_contains($string, '\\')) {
            return $string;
        }
        $body = substr($string, 1, -1);
        $closed = strlen($string) > 1 && str_ends_with($string, '"') && (strlen($body) - strlen(rtrim($body, '\\'))) % 2 === 0;
        $text = $closed ? json_decode($string) : null;
        if (! is_string($text)) {
            // PHP cannot decode a string that is cut. Another \u sequence stays,
            // and filterJsonKeys() decodes it when it is in a key.
            $text = strtr($closed ? $body : substr($string, 1), ['\\\\' => '\\', '\"' => '"', '\u0022' => '"', '\/' => '/', '\n' => "\n", '\r' => "\r", '\t' => "\t"]);
        }
        if (! self::isJsonLike($text)) {
            return $string;
        }
        $filtered = $this->filterJson($text, $parent, $mark);
        if ($filtered === $text) {
            return $string;
        }
        $json = (string) json_encode($filtered, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (strlen($json) > self::MAX_JSON_GROWTH * strlen($string)) {
            $json = '"' . self::FILTERED . '"';
        }

        return $closed ? $json : substr($json, 0, -1);
    }

    /**
     * True for text that starts as a JSON object, a JSON array or a JSON
     * string. JSON text that the app encoded two times is a JSON string.
     */
    private static function isJsonLike(string $text): bool
    {
        return in_array($text[strspn($text, " \t\n\r")] ?? '', ['{', '[', '"'], true);
    }

    private function scrubValues(string $text): string
    {
        // This rule needs the full URL, so it is the first one.
        $text = WebhookUrls::filter($text) ?? self::NOT_SCRUBBED;
        foreach (array_keys(self::VALUE_PATTERNS) as $index => $pattern) {
            if (stripos($text, self::VALUE_NEEDLES[$index]) === false) {
                continue;
            }
            $text = preg_replace($pattern, self::VALUE_PATTERNS[$pattern], $text);
            if ($text === null) {
                return self::NOT_SCRUBBED;
            }
        }
        if (strpbrk($text, '=:') !== false) {
            $text = $this->scrubKeyValues($text);
        }
        $text = $this->scrubStrongNames($text);
        if (stripos($text, 'basic') !== false) {
            $text = preg_replace_callback(self::BASIC_PATTERN, static function (array $match): string {
                $user = base64_decode($match[2], true);

                return $user !== false && str_contains($user, ':') && preg_match('/^[^\p{Cc}]+$/u', $user) === 1 ? $match[1] . self::FILTERED : $match[0];
            }, $text) ?? self::NOT_SCRUBBED;
        }
        if (str_contains($text, '--')) {
            $text = (new CommandLine($this))->filter($text);
        }
        if ($this->isForUser) {
            return UserEmails::filter($text) ?? self::NOT_SCRUBBED;
        }
        if (str_contains($text, '@')) {
            $text = preg_replace(self::EMAIL_PATTERN, self::FILTERED, $text) ?? self::NOT_SCRUBBED;
        }
        if (str_contains($text, '%40')) {
            $text = preg_replace(self::ENCODED_EMAIL_PATTERN, self::FILTERED, $text) ?? self::NOT_SCRUBBED;
        }

        return $text;
    }

    private function scrubStrongNames(string $text): string
    {
        foreach (self::STRONG_PATTERNS as $needle => $pattern) {
            if (str_contains($text, $needle)) {
                $text = preg_replace_callback(
                    $pattern,
                    fn(array $match): string => $this->isStrong($match[3]) && ($needle !== '=>' || preg_match(self::FIELD_RULES, $match[6]) !== 1)
                        ? $match[1] . $match[3] . $match[4] . self::FILTERED . $match[7]
                        : $match[0],
                    $text,
                ) ?? self::NOT_SCRUBBED;
            }
        }
        if (! str_contains($text, ':')) {
            return $text;
        }

        return preg_replace_callback(
            $this->colonPattern ??= $this->colonPattern(),
            fn(array $match): string => preg_match('/[0-9]/', $match[3]) === 1 && preg_match('/[A-Za-z]/', $match[3]) === 1
                && $this->isSensitive($match[1])
                && (strlen($match[3]) >= 16 || ! str_ends_with(strtolower($match[1]), 'token'))
                ? $match[1] . $match[2] . self::FILTERED
                : $match[0],
            $text,
        ) ?? self::NOT_SCRUBBED;
    }

    private function colonPattern(): string
    {
        $names = implode('|', array_map(static fn(string $word): string => str_replace('_', '[_\\-]', preg_quote($word, '~')), $this->strongWords));

        return '~(?<![A-Za-z0-9_.\-\[\]])([A-Za-z_][A-Za-z0-9_.\-]*+)(?<=' . $names . ')(:[ \t]*+)([^\s,;"\'()<>{}\[\]]{6,}+)~i';
    }

    private function isStrong(string $name): bool
    {
        $normal = self::normalizeKey($name);
        foreach ($this->strongWords as $word) {
            if (str_contains($normal, $word)) {
                return $this->isSensitive($name);
            }
        }

        return false;
    }

    private function scrubKeyValues(string $text): string
    {
        return preg_replace_callback(
            self::KEY_VALUE_PATTERN,
            function (array $match): string {
                $quote = $match[1];
                // "key: value" with no quotes is often prose, for example "code: 'E1'".
                $prose = $quote === '' && trim($match[3] ?? '') === ':';
                if ($prose || ! $this->isSensitive($match[2])) {
                    return $match[0];
                }
                if (($match[5] ?? '') === '=') {
                    $value = $match[6] ?? '';
                    $slashes = rtrim($value, '\\') === '' ? strlen($value) : 0;

                    return $quote . $match[2] . $quote . '=' . self::FILTERED . str_repeat(self::BACKSLASH, $slashes);
                }
                $separator = $match[3] ?? '';
                $valueQuote = substr($match[4] ?? '', 0, 1);

                return $quote . $match[2] . $quote . $separator . $valueQuote . self::FILTERED . $valueQuote;
            },
            $text,
        ) ?? self::NOT_SCRUBBED;
    }
    /**
     * Filters the value in password=\"x\". The rule for key=value reads only the
     * backslashes there. A value with no end quote ends at the next space.
     */
    private static function scrubEscapedValues(string $text): string
    {
        $mark = self::FILTERED . self::BACKSLASH;
        $out = '';
        $copied = 0;
        while (($position = strpos($text, $mark, $copied)) !== false) {
            $slashes = strspn($text, self::BACKSLASH, $position + strlen(self::FILTERED));
            $start = $position + strlen(self::FILTERED) + $slashes;
            $quote = $text[$start] ?? '';
            if ($quote !== '"' && $quote !== "'") {
                $out .= substr($text, $copied, $position - $copied) . self::FILTERED;
                $copied = $start;

                continue;
            }
            $start++;
            $quote = str_repeat('\\', $slashes) . $quote;
            $end = self::quotedEnd($text, $start, $quote) ?? $start + strcspn($text, self::VALUE_END, $start);
            $out .= substr($text, $copied, $position - $copied) . $quote . self::FILTERED;
            $copied = substr($text, $start, strlen(self::FILTERED)) === self::FILTERED ? $start + strlen(self::FILTERED) : $end;
        }

        return $out . substr($text, $copied);
    }

    /**
     * Filters the keys in the value of another key, for example
     * url='https://host/?password=x'. All the other rules are complete, and this
     * method only removes text. So it cannot show a secret that they removed.
     * Each value in quotes is its own text: a rule never reads past its end.
     *
     * @param  int  $depth  The number of values around this text.
     */
    private function scrubInnerValues(string $text, int $depth = 0): string
    {
        if (strpbrk($text, '=:') === false) {
            return $text;
        }
        $out = '';
        $copied = 0;
        $offset = 0;
        while (($found = preg_match(self::PAIR_PATTERN, $text, $match, PREG_OFFSET_CAPTURE, $offset)) === 1) {
            $start = $match[0][1] + strlen($match[0][0]);
            $quote = isset($match[5]) ? '' : $match[4][0] ?? '';
            $separator = isset($match[5]) ? '=' : trim($match[3][0] ?? '');
            $isHidden = $this->hidesValue($text, $match[0][1], $match[1][0], $match[2][0], $separator);
            if ($quote === '') {
                $offset = $start;
                if (! $isHidden) {
                    // The value can start with a key, for example a=password=x.
                    continue;
                }
                $value = substr($text, $start, strcspn($text, self::VALUE_END, $start));
                // The backslash of a quote after the value is not part of the value.
                $value = rtrim($value, '\\');
                $next = $offset = $end = $start + strlen($value);
            } else {
                $end = self::quotedEnd($text, $start, $quote);
                $next = $end === null ? null : $end + (substr($text, $end, strlen($quote)) === $quote ? strlen($quote) : 0);
                if (! $isHidden && ($end === null || $depth === self::MAX_VALUE_DEPTH)) {
                    $offset = $start - strlen($quote);

                    continue;
                }
                if ($end === null) {
                    if ($depth === 0 && strlen($quote) === 1) {
                        $offset = $start - 1;

                        continue;
                    }
                    // The text is cut. In a value, the secret can have spaces.
                    $end = $depth > 0 ? strlen($text) : $start + strcspn($text, self::VALUE_END, $start);
                }
                $offset = $next ?? $end;
                $value = substr($text, $start, $end - $start);
            }
            if ($isHidden) {
                // Without an end quote, the value can be [Filtered] already.
                $isKept = $value === self::FILTERED || ($value === '' && $next === null) || ($separator === '=>' && ($value === '' || preg_match(self::FIELD_RULES, $value) === 1));
                $clean = $isKept ? $value : self::FILTERED;
            } else {
                $clean = $this->scrubInnerValues($value, $depth + 1);
            }
            if ($clean !== $value) {
                $out .= substr($text, $copied, $start - $copied) . $clean;
                $copied = $end;
            }
        }

        // PCRE stopped at one of its limits. The text can still have a secret.
        return $found === false ? self::NOT_SCRUBBED : $out . substr($text, $copied);
    }

    /**
     * True when the value of this key is a secret.
     *
     * @param  int  $position  The start of the key with its quote.
     * @param  string  $quote  The quote of the key, or an empty string.
     */
    private function hidesValue(string $text, int $position, string $quote, string $name, string $separator): bool
    {
        if ($separator === '=>') {
            return $quote !== '' && $this->isStrong($name);
        }
        if (strlen($quote) === 1 && $position > 0 && preg_match('/[A-Za-z0-9_.\-\[\]]/', $text[$position - 1]) === 1) {
            // In "a"password": "x", the quote before the key ends another text.
            return false;
        }

        // "key: value" with no quotes is often prose, for example "code: 'E1'".
        return ($separator !== ':' || $quote !== '') && $this->isSensitive($name);
    }

    /**
     * The end of a value in quotes, or null when it has no end. The first quote
     * can have backslashes before it, for example \" in JSON text in a text. A
     * quote in such a value has more backslashes, and a quote with fewer ends
     * the text around the value.
     */
    private static function quotedEnd(string $text, int $start, string $quote): ?int
    {
        $slashes = strlen($quote) - 1;
        $from = $start;
        while (($position = strpos($text, $quote[$slashes], $from)) !== false) {
            $before = substr($text, $from, $position - $from);
            $count = strlen($before) - strlen(rtrim($before, '\\'));
            if ($count < $slashes || $count % (2 * $slashes + 2) === $slashes) {
                return $position - min($count, $slashes);
            }
            $from = $position + 1;
        }

        return null;
    }

    /**
     * True when the text is k=v pairs joined by "&": each part has "=", and
     * each key is not empty and has no white space.
     */
    private static function isPairs(string $text): bool
    {
        if ($text === '') {
            return false;
        }
        foreach (explode('&', $text) as $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) !== 2 || $parts[0] === '' || preg_match('/\s/', $parts[0]) === 1) {
                return false;
            }
        }

        return true;
    }

    private static function jsonStringEnd(string $text, int $start): int
    {
        $length = strlen($text);
        $index = $start + 1;
        while ($index < $length) {
            $index += strcspn($text, '\\"', $index);
            if (($text[$index] ?? '') === '"') {
                return $index + 1;
            }
            $index += 2;
        }

        return $length;
    }

    private static function jsonValueEnd(string $text, int $start): int
    {
        $length = strlen($text);
        if ($start >= $length) {
            return $start;
        }
        $first = $text[$start];
        if ($first === '"') {
            return self::jsonStringEnd($text, $start);
        }
        if ($first === '{' || $first === '[') {
            $depth = 0;
            $index = $start;
            while ($index < $length) {
                $byte = $text[$index];
                if ($byte === '"') {
                    $index = self::jsonStringEnd($text, $index);

                    continue;
                }
                if ($byte === '{' || $byte === '[') {
                    $depth++;
                } elseif ($byte === '}' || $byte === ']') {
                    $depth = max(0, $depth - 1);
                    if ($depth === 0) {
                        return $index + 1;
                    }
                }
                $index++;
            }

            return $length;
        }
        $index = $start;
        while ($index < $length && ! in_array($text[$index], [',', '}', ']', ' ', "\t", "\n", "\r"], true)) {
            $index++;
        }

        return $index;
    }

    private static function skipSpace(string $text, int $start): int
    {
        $length = strlen($text);
        while ($start < $length && in_array($text[$start], [' ', "\t", "\n", "\r"], true)) {
            $start++;
        }

        return $start;
    }

    public function scrubCardNumbers(string $text): string
    {
        if (strlen($text) < 13 || strpbrk($text, '0123456789') === false) {
            return $text;
        }
        // In about 1 of 500 UUIDs, some digits pass the check of a card number.
        $parts = preg_split(self::UUID_PATTERN, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return self::NOT_SCRUBBED;
        }
        foreach ($parts as $index => $part) {
            // Each second part is a UUID.
            if ($index % 2 === 0) {
                $parts[$index] = preg_replace_callback(
                    $this->isForUser ? self::USER_CARD_PATTERN : '/\d(?:[ -]?\d){12,18}/',
                    static function (array $match): string {
                        $digits = str_replace([' ', '-'], '', $match[0]);

                        // No card starts with 0, 1 or 20. A time in milliseconds
                        // starts with 1, and a date such as 20261224 with 20.
                        $isCard = $digits[0] > '1' && ! str_starts_with($digits, '20') && self::luhn($digits);

                        return $isCard ? self::FILTERED : $match[0];
                    },
                    $part,
                ) ?? self::NOT_SCRUBBED;
            }
        }

        return implode('', $parts);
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
