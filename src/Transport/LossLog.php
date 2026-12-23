<?php

declare(strict_types=1);

namespace Mothtrap\Transport;

use Mothtrap\SdkLogger;

/**
 * Writes the log lines about lost events: the start of a wait, the first drop
 * of a process, the end of a process, and the recovery. It never writes one
 * line for each event.
 *
 * All the processes together write one line at the start of a pause or of a
 * rate limit. A process of the CLI, for example a cron job, also writes one
 * line for itself, because a person reads the output of that process and not
 * the output of the other one.
 *
 * @internal
 */
final class LossLog
{
    /** @var array<string, true> The kinds of wait that this process has in its log. */
    private array $told = [];

    /** The dropped events that the log already has. */
    private int $reported = 0;

    private int $reportedFull = 0;

    /** The number of all the drops at the start of the send, or null outside a send. */
    private ?int $dropsBeforeSend = null;

    /**
     * @param  bool  $ownLines  True for a process that writes lines for itself. In a web server, each request is a new client, so these lines are too many.
     */
    public function __construct(
        private readonly SendState $state,
        private readonly SdkLogger $logger,
        private readonly string $host,
        private readonly bool $ownLines,
    ) {}

    /**
     * A failed send also drops the events that wait for the next batch. Its
     * line has these events, so the later lines must not count them again.
     */
    public function sendStarts(): void
    {
        $this->dropsBeforeSend = array_sum($this->state->dropped());
    }

    public function sendEnds(): void
    {
        $this->dropsBeforeSend = null;
    }

    /**
     * @param  float|null  $seconds  The length of the pause, or null when another process started it.
     * @param  int  $lost  The events of the send that started the pause.
     */
    public function pause(?float $seconds, string $cause, int $lost): void
    {
        if ($seconds === null) {
            $this->dropped('event', $lost);

            return;
        }
        $this->told['outage pause'] = true;
        $this->logger->write(sprintf(
            'Outage pause of %d seconds for %s: %s.%s Until the end of the pause, the SDK sends nothing and drops the events.',
            (int) ceil($seconds),
            $this->host,
            $cause,
            $this->lost($lost),
        ));
    }

    /**
     * @param  bool  $first  False when another process got the refusal at the same time and writes the line.
     */
    public function turnOff(bool $first, string $message, int $lost): void
    {
        if (! $first) {
            $this->dropped('event', $lost);

            return;
        }
        $this->told['refusal'] = true;
        $this->logger->write($message . $this->lost($lost));
    }

    /**
     * A 429 answer, or a Mothtrap-Rate-Limits header of another answer.
     */
    public function rateLimit(int $lost): void
    {
        $block = $this->state->takeNewBlock();
        if ($block === null) {
            if ($lost > 0) {
                $this->dropped('event', $lost);
            }

            return;
        }
        if ($lost === 0 && array_intersect($block['types'], ['*', 'event', 'deploy']) === []) {
            // The SDK sends no item of these types.
            return;
        }
        $this->told['rate limit'] = true;
        $this->logger->write(sprintf(
            'Rate limit of %s for %d seconds: the server accepts no %s from this key.%s Until the end of this time, the SDK drops them.',
            $this->host,
            (int) ceil($block['seconds']),
            in_array('*', $block['types'], true) ? 'items' : 'items of the type ' . implode(', ', $block['types']),
            $this->lost($lost),
        ));
    }

    /**
     * This process dropped an item because of a wait. The first drop gives a
     * line, when this process did not write a line about this wait.
     */
    public function dropped(string $type, int $lost = 0): void
    {
        if (! $this->ownLines) {
            return;
        }
        $wait = $this->state->waitFor($type);
        if ($wait === null || isset($this->told[$wait['kind']])) {
            return;
        }
        $this->told[$wait['kind']] = true;
        $this->logger->write(sprintf(
            'This process drops its events for %s until %s UTC. Cause: %s, %s.%s',
            $this->host,
            gmdate('Y-m-d H:i:s', (int) ceil($wait['until'])),
            $wait['kind'],
            $wait['cause'],
            $this->lost($lost),
        ));
    }

    /**
     * The server accepted a send. If this process dropped events before, the
     * wait is over.
     */
    public function accepted(): void
    {
        if ($this->state->waitFor('event') !== null) {
            return;
        }
        $this->told = [];
        $drops = $this->newDrops();
        if ($drops > 0) {
            $this->reported += $drops;
            $this->logger->write(sprintf('The SDK sends events to %s again. This process dropped %s before.', $this->host, self::events($drops)));
        }
    }

    /**
     * The drops of a full buffer have their own line, because the server did
     * not cause them.
     */
    public function fullBuffer(): void
    {
        $full = $this->state->droppedByFullBuffer();
        $drops = $full - $this->reportedFull;
        if ($this->ownLines && $drops > 0) {
            $this->reportedFull = $full;
            $this->logger->write(sprintf('The buffer was full, so this process dropped %s.', self::events($drops)));
        }
    }

    /**
     * The process ends. If the first drop has its line, one dropped event
     * gives no second line.
     */
    public function end(): void
    {
        $this->fullBuffer();
        $drops = $this->newDrops();
        if ($this->ownLines && $drops > ($this->told === [] ? 0 : 1)) {
            $this->reported += $drops;
            $this->logger->write(sprintf('This process ends. It dropped %s for %s.', self::events($drops), $this->host));
        }
    }

    /**
     * After a fork, the child has the counters of its parent. The parent
     * writes the lines about them.
     */
    public function forgetParentProcess(): void
    {
        $this->told = [];
        $this->reportedFull = $this->state->droppedByFullBuffer();
        $this->reported += $this->newDrops();
    }

    private function newDrops(): int
    {
        return array_sum($this->state->dropped()) - $this->state->droppedByFullBuffer() - $this->reported;
    }

    private function lost(int $count): string
    {
        if ($this->dropsBeforeSend !== null) {
            $drops = array_sum($this->state->dropped());
            $this->reported += $drops - $this->dropsBeforeSend;
            $this->dropsBeforeSend = $drops;
        }

        return $count > 0 ? ' This send lost ' . self::events($count) . '.' : '';
    }

    private static function events(int $count): string
    {
        return $count . ($count === 1 ? ' event' : ' events');
    }
}
