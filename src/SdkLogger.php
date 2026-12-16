<?php

declare(strict_types=1);

namespace Rustybar;

use Closure;

/**
 * Logs the problems of the SDK itself. Each message goes out one time for
 * each process, so a broken setup does not fill the log.
 */
final class SdkLogger
{
    /** @var array<string, true> */
    private array $seen = [];

    /** @var Closure(string): void */
    private Closure $writer;

    /**
     * @param  (callable(string): void)|null  $writer  The default writer is error_log().
     */
    public function __construct(?callable $writer = null)
    {
        $this->writer = $writer !== null
            ? Closure::fromCallable($writer)
            : static function (string $message): void {
                error_log($message);
            };
    }

    public function error(string $message): void
    {
        if (isset($this->seen[$message])) {
            return;
        }
        $this->seen[$message] = true;

        try {
            ($this->writer)('[rustybar] ' . $message);
        } catch (\Throwable) {
            // The logger of the app failed. The SDK never throws into the app.
        }
    }
}
