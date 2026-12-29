<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

/**
 * The number of characters that the rules can read for all the texts of one event.
 *
 * The limit of Source is for one text. An event can have thousands of texts, and
 * the app waits for the rules. After the limit, a text becomes [Truncated]. So no
 * text goes out before the rules read it.
 *
 * The limit counts characters, so an event is the same on a fast and on a slow
 * server. A limit of time comes second. The SDK has more than one scrubber for
 * one event, and all of them use the same budget.
 *
 * @internal
 */
final class Budget
{
    /** Goes in place of a text that the rules did not read. */
    public const TRUNCATED = '[Truncated]';

    /** The characters for one event, and for the breadcrumb that the app adds. */
    public const EVENT = 200_000;

    public const BREADCRUMB = 12_000;

    /** In seconds of processor time. A busy machine does not use them up. */
    public const SECONDS = 0.5;

    private const APP = 0;

    private const REQUEST = 1;

    private const BODY = 2;

    /**
     * A client writes the data of the request. So this data has its own limits, and it
     * cannot use the limit of the app. The body has one limit. The URL, the query, the
     * headers and the cookies have the other one, so they cannot use the limit of the body.
     */
    private const SHARES = [self::APP => 1.0, self::REQUEST => 0.15, self::BODY => 0.25];

    /** Short texts have a little more space, so a few long texts do not remove all the data after them. */
    private const SHORT = 512;

    private const SHORT_SHARE = 1.125;

    /** Each text and each key has a fixed cost. */
    private const EACH = 32;

    /** The rules start a search at each of these characters, so each one costs more: "@", ":" and "=". */
    private const MARKS = [0x40 => 8, 0x3A => 16, 0x3D => 16];

    /** A look at the clock costs more than the rules for a shorter text. */
    private const MEASURED = 512;

    /** The tests change them. */
    public static int $limit = self::EVENT;

    public static float $seconds = self::SECONDS;

    /** Null outside a capture. Then there is no limit. */
    private static ?self $current = null;

    /** @var array<int, int> The characters that each part used. */
    private array $used = [self::APP => 0, self::REQUEST => 0, self::BODY => 0];

    /** The part of the event that the rules read now. */
    private int $part = self::APP;

    /** The number of texts that became [Truncated]. */
    private int $refused = 0;

    private float $time = 0.0;

    /** True while the rules read a text. They also call themselves for the parts of the text. */
    private bool $isReading = false;

    private function __construct(
        private readonly int $size,
        /**
         * Before the scrub of the event, the SDK applies the rules to each long text
         * that it cuts. This work can use half of the limit. The other half is for the
         * scrub, which starts with the message.
         */
        private bool $canUseAll,
        /**
         * The first long text of a breadcrumb always passes. Its length has a limit, and
         * the developer needs its start, for example the start of a long query.
         */
        private bool $passesNext = false,
    ) {}

    /**
     * Starts the budget of an event. It returns the budget from before, for stop().
     */
    public static function start(): ?self
    {
        $outer = self::$current;
        self::$current = new self(self::$limit, false);

        return $outer;
    }

    /** Starts the budget of a breadcrumb. */
    public static function startBreadcrumb(): ?self
    {
        $outer = self::$current;
        self::$current = new self(min(self::BREADCRUMB, self::$limit), true, true);

        return $outer;
    }

    public static function stop(?self $outer): void
    {
        self::$current = $outer;
    }

    /** The scrub of the event starts. */
    public static function useAll(): void
    {
        if (self::$current !== null) {
            self::$current->canUseAll = true;
        }
    }

    /**
     * Does work on the data of the request, with the limit for this data.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function forRequest(callable $work): mixed
    {
        return self::forPart(self::REQUEST, $work);
    }

    /**
     * Does work on the body of the request, with the limit for this data.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function forBody(callable $work): mixed
    {
        return self::forPart(self::BODY, $work);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private static function forPart(int $part, callable $work): mixed
    {
        $budget = self::$current;
        if ($budget === null) {
            return $work();
        }
        $outer = $budget->part;
        $budget->part = $part;
        try {
            return $work();
        } finally {
            $budget->part = $outer;
        }
    }

    public static function isOver(): bool
    {
        return self::$current !== null && ! self::$current->hasSpace(0);
    }

    /** The number of texts that did not fit, for a caller that can do the work again in the next event. */
    public static function refused(): int
    {
        return self::$current->refused ?? 0;
    }

    /** True when the parts that can wait must wait. */
    public static function isLow(): bool
    {
        return self::$current !== null && (self::$current->used[self::APP] > self::$current->size / 4 || self::$current->time > self::$seconds / 4);
    }

    /** Takes the characters of a key. */
    public static function take(int $length): void
    {
        if (self::$current?->isReading === false) {
            self::$current->add($length + self::EACH);
        }
    }

    /**
     * Applies the rules to a text. If the text is too long for the rest of the limit,
     * it becomes [Truncated].
     *
     * @param  callable(): string  $rules
     */
    public static function read(string $text, callable $rules): string
    {
        $budget = self::$current;
        if ($budget === null || $budget->isReading) {
            return $rules();
        }
        $length = strlen($text);
        $size = self::EACH + $length + Cards::cost($text);
        $counts = count_chars($text, 1);
        foreach (self::MARKS as $mark => $cost) {
            $size += ($counts[$mark] ?? 0) * ($cost - 1);
        }
        if (! $budget->hasSpace($size) && ! $budget->passesNext) {
            $budget->refused++;

            return self::TRUNCATED;
        }
        $budget->passesNext = false;
        $budget->add($size);
        $start = $length < self::MEASURED ? null : self::now();
        $budget->isReading = true;
        try {
            return $rules();
        } finally {
            $budget->isReading = false;
            $budget->time += $start === null ? 0.0 : self::now() - $start;
        }
    }

    private function add(int $size): void
    {
        $this->used[$this->part] += $size;
    }

    private function hasSpace(int $size): bool
    {
        $limit = $this->size * self::SHARES[$this->part] * ($this->canUseAll ? 1.0 : 0.5) * ($size <= self::SHORT ? self::SHORT_SHARE : 1.0);

        return $this->time <= self::$seconds && $this->used[$this->part] + $size <= $limit;
    }

    private static function now(): float
    {
        // With threads, getrusage() gives the time of all of them.
        $usage = PHP_ZTS === 0 && function_exists('getrusage') ? getrusage() : false;
        $time = 0.0;
        foreach (['ru_utime.tv_sec' => 1, 'ru_stime.tv_sec' => 1, 'ru_utime.tv_usec' => 1e6, 'ru_stime.tv_usec' => 1e6] as $name => $divisor) {
            $part = $usage[$name] ?? null;
            if (! is_int($part)) {
                return hrtime(true) / 1e9;
            }
            $time += $part / $divisor;
        }

        return $time;
    }
}
