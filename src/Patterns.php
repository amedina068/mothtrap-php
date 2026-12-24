<?php

declare(strict_types=1);

namespace Mothtrap;

/**
 * The patterns of one ignore option. A text such as "/^x/i" is a regular
 * expression. Any other text means "contains" for a message. For a name, for
 * example a transaction, it means "equal", and "*" stands for any characters.
 *
 * A pattern of the app never stops the app: a bad pattern gives a problem for
 * the log and matches nothing.
 *
 * @internal
 */
final class Patterns
{
    /** The rules read this part of a text. A message of the event has the same limit. */
    private const MAX_TEXT = 8192;

    /**
     * The modifiers of PHP, and one letter that is not a modifier, for example
     * "I" or the "g" of JavaScript. Such a letter makes the pattern bad, and not
     * a text that never matches. A path such as "/var/www/app" is a text.
     */
    private const EXPRESSION = '~^/.+/(?:[gimsuxADJU]*|[A-Za-z])$~Ds';

    /**
     * @param  list<string>  $texts
     * @param  list<string>  $expressions
     */
    private function __construct(
        public readonly array $texts,
        public readonly array $expressions,
        private readonly bool $areNames,
    ) {}

    /**
     * @param  bool  $areNames  True for the names of transactions and loggers.
     * @param  list<string>  $problems  Gets one text for each bad pattern. The text does not have the pattern.
     */
    public static function read(string $option, mixed $value, bool $areNames, array &$problems): self
    {
        $texts = $expressions = [];
        $value = is_string($value) ? [$value] : ($value ?? []);
        if (! is_array($value)) {
            $problems[] = "The option {$option} must be a list of texts, so it has no effect.";
            $value = [];
        }
        $position = 0;
        foreach ($value as $pattern) {
            $position++;
            $isExpression = is_string($pattern) && preg_match(self::EXPRESSION, $pattern) === 1;
            if (! is_string($pattern) || trim($pattern) === ''
                || ($isExpression && Quiet::run(static fn(): int|false => preg_match($pattern, '')) === false)) {
                $problems[] = "Pattern {$position} of the option {$option} is not a valid text or regular expression, so the SDK ignores this pattern.";
            } elseif ($isExpression) {
                $expressions[] = $pattern;
            } else {
                $texts[] = $pattern;
            }
        }

        return new self($texts, $expressions, $areNames);
    }

    public function isEmpty(): bool
    {
        return $this->texts === [] && $this->expressions === [];
    }

    public function match(string $text): bool
    {
        if ($this->isEmpty()) {
            return false;
        }
        $text = Serializer::cut($text, self::MAX_TEXT);
        foreach ($this->texts as $pattern) {
            if ($this->areNames ? self::isName($pattern, $text) : str_contains($text, $pattern)) {
                return true;
            }
        }
        foreach ($this->expressions as $pattern) {
            // PCRE gives false when it stops at one of its limits.
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reads the name one time for each part between two "*", with no
     * backtracking.
     */
    private static function isName(string $pattern, string $name): bool
    {
        $parts = explode('*', $pattern);
        $first = array_shift($parts);
        $last = array_pop($parts);
        if ($last === null) {
            return $first === $name;
        }
        if (! str_starts_with($name, $first) || ! str_ends_with($name, $last) || strlen($name) < strlen($first) + strlen($last)) {
            return false;
        }
        $name = substr($name, strlen($first), strlen($name) - strlen($first) - strlen($last));
        $offset = 0;
        foreach ($parts as $part) {
            $found = strpos($name, $part, $offset);
            if ($found === false) {
                return false;
            }
            $offset = $found + strlen($part);
        }

        return true;
    }
}
