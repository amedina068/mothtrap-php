<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

/**
 * A text with the count of the work on it.
 *
 * The text comes from unknown people. A rule that starts a search at each key
 * can read the same bytes many times. So each search counts the bytes that it
 * reads. After too many bytes, a search ends at once, and the rule puts
 * [Filtered] in place of the rest of the text.
 *
 * @internal
 */
final class Source
{
    /** How many times the searches can read a text. A usual text needs 5 or fewer. */
    private const MAX_READS = 16;

    /** The bytes that the searches can read in each text, also in a short one. */
    private const FREE = 1024;

    public const SPACE = " \t\n\f\r";

    /** The end of the part that the searches read. */
    public int $length;

    private int $read = 0;

    private readonly int $limit;

    public function __construct(public readonly string $text)
    {
        $this->length = strlen($text);
        $this->limit = $this->length * self::MAX_READS + self::FREE;
    }

    /**
     * True when the searches read too many bytes. The results of the last
     * searches are then not correct, so the rule must not use them.
     */
    public function isOver(): bool
    {
        return $this->read > $this->limit;
    }

    public function count(int $bytes): void
    {
        $this->read += $bytes;
    }

    /** The byte at the index, or an empty string. */
    public function at(int $index): string
    {
        return $index >= 0 && $index < $this->length ? $this->text[$index] : '';
    }

    public function part(int $start, int $end): string
    {
        return $start >= 0 && $end > $start ? substr($this->text, $start, $end - $start) : '';
    }

    /**
     * The number of bytes from the start that are in the list.
     *
     * @phpstan-impure
     */
    public function run(int $start, string $bytes): int
    {
        if ($start >= $this->length) {
            return 0;
        }
        if ($this->read > $this->limit) {
            return $this->length - $start;
        }
        $length = strspn($this->text, $bytes, $start, $this->length - $start);
        $this->read += $length;

        return $length;
    }

    /**
     * The number of bytes from the start that are not in the list.
     *
     * @phpstan-impure
     */
    public function runTo(int $start, string $bytes): int
    {
        if ($start >= $this->length) {
            return 0;
        }
        if ($this->read > $this->limit) {
            return $this->length - $start;
        }
        $length = strcspn($this->text, $bytes, $start, $this->length - $start);
        $this->read += $length;

        return $length;
    }

    /**
     * The number of bytes before the end, and not before the start, that are in the list.
     *
     * @phpstan-impure
     */
    public function back(int $start, int $end, string $bytes, bool $not = false): int
    {
        if ($this->read > $this->limit || $end <= $start) {
            return 0;
        }
        $length = 0;
        while ($length < $end - $start && str_contains($bytes, $this->text[$end - $length - 1]) !== $not) {
            $length++;
        }
        $this->read += $length;

        return $length;
    }

    /**
     * The first index from the start, and before the end, with a byte of the list.
     *
     * @phpstan-impure
     */
    public function find(int $start, int $end, string $bytes): ?int
    {
        $end = min($end, $this->length);
        if ($start > $end || $this->read > $this->limit) {
            return null;
        }
        $length = strcspn($this->text, $bytes, $start, $end - $start);
        $this->read += $length;

        return $start + $length < $end ? $start + $length : null;
    }

    /**
     * The last index before the end, and not before the start, with this byte.
     *
     * @phpstan-impure
     */
    public function findBack(int $start, int $end, string $byte): ?int
    {
        $back = $this->back($start, $end, $byte, true);
        // A walk over adjacent quotes finds each one at a distance of 0. It
        // counts the byte that it finds, or a long walk has no cost.
        $this->read++;

        return $back < max(0, $end - $start) && $this->read <= $this->limit ? $end - $back - 1 : null;
    }

    /** @phpstan-impure */
    public function skipSpace(int $start): int
    {
        return $start + $this->run($start, self::SPACE);
    }
}
