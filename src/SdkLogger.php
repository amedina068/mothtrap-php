<?php

declare(strict_types=1);

namespace Mothtrap;

use Closure;
use Mothtrap\Transport\AtomicStateStoreInterface;

/**
 * Logs the problems of the SDK itself.
 */
final class SdkLogger
{
    /** The same setup problem goes into the log of a web server one time in this time. */
    public const SETUP_SECONDS = 3600;

    private const MAX_SEEN = 100;

    private const MAX_LENGTH = 2000;

    /** @var array<string, true> */
    private array $seen = [];

    /** @var Closure(string): void */
    private Closure $writer;

    /**
     * @param  (callable(string): void)|null  $writer  The default writer is error_log().
     * @param  AtomicStateStoreInterface|null  $shared  Remembers the setup problems for all the web requests.
     */
    public function __construct(?callable $writer = null, private readonly ?AtomicStateStoreInterface $shared = null)
    {
        $this->writer = $writer !== null
            ? Closure::fromCallable($writer)
            : static function (string $message): void {
                error_log($message);
            };
    }

    /**
     * Writes each message one time for each process, so a broken setup does
     * not fill the log.
     */
    public function error(string $message): void
    {
        if (isset($this->seen[$message]) || count($this->seen) >= self::MAX_SEEN) {
            return;
        }
        $this->seen[$message] = true;
        $this->write($message);
    }

    /**
     * Writes a problem that each process finds again, for example a missing
     * key. In a web server, each request can be a new process of the SDK, so
     * all the requests together write the message one time in an hour.
     */
    public function setup(string $message): void
    {
        if (isset($this->seen[$message])) {
            return;
        }
        try {
            if ($this->shared !== null && ! $this->shared->add('mothtrap.log.' . $message, 1, self::SETUP_SECONDS)) {
                $this->seen[$message] = true;

                return;
            }
        } catch (\Throwable) {
            // The requests have no shared store. The message is more useful
            // than a short log.
        }
        $this->error($message);
    }

    /**
     * Writes the message each time.
     */
    public function write(string $message): void
    {
        // A part of the message can come from the answer of a server, so it
        // must stay on one line.
        $line = strtr(substr($message, 0, self::MAX_LENGTH), ["\r" => ' ', "\n" => ' ', "\0" => ' ', "\e" => ' ']);
        try {
            ($this->writer)('[mothtrap] ' . $line);
        } catch (\Throwable) {
            // The logger of the app failed. The SDK never throws into the app.
        }
    }
}
