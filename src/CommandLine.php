<?php

declare(strict_types=1);

namespace Mothtrap;

/**
 * Filters the values of the command options with a sensitive name, for
 * example --password=x and --token x. The message of a failed process has its
 * command line.
 *
 * A text about an option stays, for example "The --token option is required".
 * Each pattern reads the text one time, with no backtracking.
 *
 * @internal Scrubber::scrubText() uses it.
 */
final class CommandLine
{
    /** The quote before the option, and the name of the option. */
    private const OPTION = '~(?<![\w\-])(["\']?)--([A-Za-z0-9][\w.:\-\[\]]*+)~';

    /**
     * The space before a separate value. The next option starts with "-". A
     * sign with no word, or one of these words, is part of a sentence.
     */
    private const SPACE = '~\G\s++(?!["\']?-)(?!(?:[^\w\s"\']++|(?:' . self::PROSE . ')[.,;:!?)\]"\'`]*+)(?:\s|\z))~';

    private const PROSE = 'a|an|and|are|argument|as|at|by|can|cannot|does|flag|for|has|if|in|is|must|needs|not|of|on'
        . '|option|options|or|parameter|requires|the|to|value|was|when|will|with|without';

    /** A quoted option, for example '--token' 'x'. Then a shell line has quotes around the value too. */
    private const QUOTED_SPACE = '~\G["\']\s++(?=["\'])(?!["\']-)~';

    /**
     * The value in a quoted option, for example '--token=a b'. The closing
     * quote stays. A shell writes a single quote in the value as '\'' or '"'"'.
     */
    private const QUOTED = ['"' => '~\G(?:[^"\\\\]++|\\\\.)*+~s', "'" => '~\G[^\']*+(?:\'(?:\\\\\'|"\'")\'[^\']*+)*+~'];

    /**
     * A value in shell syntax. It can have quoted parts. When it starts with a
     * quote and the text has no closing quote, the value ends with the text.
     */
    private const VALUE = '~\G(?:"(?:[^"\\\\]++|\\\\.)*+(?:"|\z)|\'[^\']*+(?:\'|\z))?+'
        . '(?:[^\s"\'\\\\]++|\\\\.|"(?:[^"\\\\\n]++|\\\\.)*+"|\'[^\'\n]*+\')*+~s';

    public function __construct(private readonly Scrubber $scrubber) {}

    public function filter(string $text): string
    {
        if (! str_contains($text, '--')) {
            return $text;
        }
        $out = '';
        $copied = 0;
        $offset = 0;
        while (($found = preg_match(self::OPTION, $text, $match, PREG_OFFSET_CAPTURE, $offset)) === 1) {
            $offset = $match[0][1] + strlen($match[0][0]);
            if (! $this->scrubber->isSensitive($match[2][0])) {
                continue;
            }
            $quote = $match[1][0];
            if (($text[$offset] ?? '') === '=') {
                $start = $offset + 1;
                $pattern = $quote === '' ? self::VALUE : self::QUOTED[$quote];
            } elseif (preg_match($quote !== '' && ($text[$offset] ?? '') === $quote ? self::QUOTED_SPACE : self::SPACE, $text, $space, 0, $offset) === 1
                && ! in_array(substr($match[2][0], -1), ['.', ':'], true)) {
                $start = $offset + strlen($space[0]);
                $pattern = self::VALUE;
            } else {
                continue;
            }
            if (preg_match($pattern, $text, $value, 0, $start) !== 1) {
                return Scrubber::NOT_SCRUBBED;
            }
            $offset = $start + strlen($value[0]);
            if ($value[0] !== '') {
                $out .= substr($text, $copied, $start - $copied) . Scrubber::FILTERED;
                $copied = $offset;
            }
        }

        // PCRE stopped at one of its limits. The text can still have a secret.
        return $found === false ? Scrubber::NOT_SCRUBBED : $out . substr($text, $copied);
    }
}
