<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

/**
 * What a usual name tells about its value. "token_type" and "password_length"
 * have a word of the rules, and they hold no secret.
 *
 * @internal
 */
enum Usual
{
    /** A number of tokens. All other values are secrets. */
    case Count;

    /** A number or an object of numbers. */
    case Usage;

    /** A usual word. */
    case Word;

    /** A mark such as <s>, or a usual word. */
    case Mark;

    /** The id of a record. It can be random. */
    case Id;

    /** The answer to a check of a card. */
    case Check;

    /** A text that is not random. */
    case Text;

    // The key tells about a password. A person selects a password, so it does
    // not look random. The value stays only when it has the form that the end of
    // the name tells.

    /** password_enabled: 1 */
    case Flag;

    /** password_attempts: 3 */
    case Number;

    /** password_updated_at: 2026-12-24 */
    case Date;

    /** token_ttl: 1h */
    case Time;

    /** password_type: bcrypt */
    case Kind;

    /** password_algorithm: argon2id */
    case Algorithm;

    /** session_store: redis */
    case Store;

    /** password_hashers: ["app.auth.Hasher"] */
    case Klass;

    /** password_path: /run/secrets/db */
    case Path;

    /** password_domain: auth.example.com */
    case Host;

    /** password_version: 3 */
    case Version;

    /** pin_color: #ff0000 */
    case Color;

    /** password_label: Your password */
    case Label;

    /** password_error: The password is too short. */
    case Sentence;

    /** The ends of a name that tells about a secret and holds none, and the form of their values. */
    private const ENDS = [
        '_type' => self::Kind, '_provider' => self::Kind, '_status' => self::Kind, '_enabled' => self::Flag, '_app' => self::Kind,
        '_method' => self::Kind, '_count' => self::Number, '_at' => self::Date, '_expires_in' => self::Number, '_driver' => self::Kind,
        '_guard' => self::Kind, '_guards' => self::Kind, '_model' => self::Klass, '_engine' => self::Klass, '_backend' => self::Klass,
        '_backends' => self::Klass, '_path' => self::Path, '_policy' => self::Kind, '_timeout' => self::Number, '_age' => self::Number,
        '_domain' => self::Host, '_expires' => self::Date, '_attempts' => self::Number, '_origins' => self::Kind, '_hashers' => self::Klass,
        '_validators' => self::Klass, '_version' => self::Version, '_balance' => self::Number, '_color' => self::Color,
        '_position' => self::Kind, '_label' => self::Label, '_header_name' => self::Kind, '_cookie_name' => self::Kind,
        '_defaults' => self::Kind, '_generator' => self::Klass, '_mode' => self::Kind, '_source' => self::Kind, '_strength' => self::Kind,
        '_error' => self::Sentence, '_secure' => self::Flag, '_length' => self::Number, '_ttl' => self::Time, '_expiration' => self::Time,
        '_algorithm' => self::Algorithm, '_store' => self::Store,
    ];

    /** The ends with a value of one form after each name, for example "token_ttl". */
    private const FORM_ENDS = ['_secure', '_length', '_ttl', '_expiration', '_algorithm', '_store'];

    private const IDS = ['auth_id', 'auth_user_id', 'tokenable_id', 'token_id', 'pin_id', 'account_sid', 'message_sid', 'call_sid'];

    private const TEXTS = ['token_name', 'secret_name', 'token_url', 'auth_url', 'authorization_url', 'tokenizer', 'stop_token'];

    /** The words before "_app" in the name of an app. "password_app" is a password. */
    private const APP = '~(?:^|_)(?:auth|oauth2?|session|authentication|authorization)_app$~D';

    /** The name of a value that a person selects or types: a password, a PIN or a code of one use. */
    private const SELECTED = '~password|passwd|pwd|passphrase|passcode|contrase|secret|cvv|cvc|code(?:_|$)'
        . '|(?:^|_)(?:pass|dbpass|pin|otp|totp|nip|clave|senha|mdp)[0-9]*(?:_|$)~D';

    /** Null for a name that can hold a secret. */
    public static function of(string $key): ?self
    {
        $split = Keys::withoutEnd(Keys::split($key));
        $kind = self::ofName($split);
        if ($kind === null && str_contains($split, '.') && strpbrk($split, '[]') === false) {
            // "session.timeout" is "session_timeout". The dot is not a part of the names of an id.
            $kind = self::ofName(strtr($split, '.', '_'));

            return $kind === self::Id ? null : $kind;
        }

        return $kind;
    }

    private static function ofName(string $split): ?self
    {
        $length = strlen($split) - strcspn(strrev($split), '.[]');
        $before = substr($split, 0, $length);
        $kind = self::kind(substr($split, $length));

        // "password[login_type]" is a part of a password.
        return $kind === null || ($before !== '' && Keys::isSecret($before)) ? null : $kind;
    }

    private static function kind(string $name): ?self
    {
        $isSelected = preg_match(self::SELECTED, $name) === 1;
        if ($name === 'cvc_check') {
            return self::Check;
        }
        if (preg_match('~.(?:_usage|_tokens_details)$~sD', $name) === 1) {
            return self::Usage;
        }
        // The full name "tokens" is a list of tokens.
        if ($name !== 'tokens' && preg_match('~(?:^|_)tokens(?:_|$)~D', $name) === 1 && (! $isSelected || str_ends_with($name, '_tokens'))) {
            return ! $isSelected && preg_match('~(?:^|_)reset(?:_|$)~D', $name) === 1 ? self::Time : self::Count;
        }
        if ($name === 'eos_token' || $name === 'bos_token' || $name === 'pad_token') {
            return self::Mark;
        }
        if ($name === 'authenticator' || $name === 'authenticators') {
            return self::Word;
        }
        if (in_array($name, self::IDS, true)) {
            return self::Id;
        }
        if (in_array($name, self::TEXTS, true)) {
            return self::Text;
        }
        foreach (self::ENDS as $end => $form) {
            if (str_ends_with($name, $end) && $name !== $end && ($end !== '_app' || preg_match(self::APP, $name) === 1)) {
                return $isSelected || in_array($end, self::FORM_ENDS, true) ? $form : self::Text;
            }
        }

        return null;
    }
}
