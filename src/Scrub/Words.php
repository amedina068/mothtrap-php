<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

/**
 * The look for a sensitive word in a body that is only text. A text such as CSV
 * can have a secret in a form that no rule reads. Then a word such as "password"
 * is the only sign of it.
 *
 * @internal
 */
final class Words
{
    /** A body has 64 KB or less. Only an event of the app can have a longer one. */
    private const MAX_LENGTH = 100_000;

    /**
     * A short word is also in usual words, for example "compass", so the name must
     * end with it. "ssn" and "dsn" are in "classname" and "kidsname", where a vowel
     * follows.
     */
    private const SENSITIVE = '~pass_?+(?:w(?:or)?d|phrase|code)|pwd|secret|token|auth|bearer|jwt|contrase|credential|cookie'
        . '|(?:api|access|private|encryption|license)_?+key|sess(?:ion|id)|[cx]srf|credit_?+card'
        . '|c(?:ard|c)_?+number|cv[cv]|[ds]sn(?:url|enc|id|[^aeiou]|$)|signature'
        . '|(?:access|otp|security|verification|recovery)_?+code'
        . '|(?:^|[^a-z])(?:[ds]sn|(?:o_?tp|p_?in|s_?id|sig)(?:[^a-z]|$)|(?:db)?pass$)|^clave$~m';

    /** Usual words that contain a sensitive word. */
    private const USUAL = '~author(?!i[sz]|.{0,6}(?:otp|pin|sid|sig|pass|clave))'
        . '|(?:token|session)s?_?(?:count|limit|lifetime|minutes|seconds)(?=]|$)|boarding_pass$'
        . '|(?:authentic(?:ity)?(?!a)|possession(?:s(?!e|i[dg]|sn))?'
        . '|secretar(?:y|ies|iats?|ias?|ios?)(?![a-z])'
        . '|(?<![a-z])assess(?=id(?![a-z])))(?!.{0,4}clave)~m';

    /** The end of a part of a name: userPin and DBPass are user_pin and db_pass. */
    private const WORD_ENDS = ['~[a-z0-9](?=[A-Z])|[A-Z](?=[A-Z][a-z])~', '~[a-z](?=[A-Z])~'];

    /** True for a text that has a word such as "password". An error of PCRE also gives true. */
    public static function hasSensitive(string $text): bool
    {
        $text = substr($text, 0, self::MAX_LENGTH);
        $lines = [];
        foreach (self::WORD_ENDS as $end) {
            $split = preg_replace($end, '$0_', $text);
            if ($split === null) {
                return true;
            }
            $lines[] = strtolower(strtr($split, '- ', '__'));
        }
        $words = preg_replace(self::USUAL, '*', implode("\n", $lines));

        return $words === null || preg_match(self::SENSITIVE, $words) !== 0;
    }
}
