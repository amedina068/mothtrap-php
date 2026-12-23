<?php

declare(strict_types=1);

namespace Mothtrap;

use Closure;
use Mothtrap\Transport\FileStateStore;
use Mothtrap\Transport\SendState;

/**
 * Logs the problems of the SDK itself.
 *
 * In PHP-FPM with no error_log setting, error_log() writes to the web server
 * through the request. After fastcgi_finish_request(), the request is closed
 * and the line goes nowhere. The SDK sends after that call. So the logger
 * keeps a late line in a file, and a later request writes it.
 *
 * Each request looks for these lines. So the logger never uses the state_store
 * of the app, for example a Redis: a slow store then makes each page slow.
 */
final class SdkLogger
{
    /** The same setup problem goes into the log of a web server one time in this time. */
    public const SETUP_SECONDS = 3600;

    private const MAX_SEEN = 100;

    private const MAX_LENGTH = 2000;

    private const MAX_LATE = 10;

    private const LATE_SECONDS = 86400;

    /** @var array<string, true> */
    private array $seen = [];

    /** @var Closure(string): void */
    private Closure $writer;

    private readonly bool $losesLateLines;

    /** The logger keeps the options and not the key, because a dump of the options hides the key. */
    private ?Options $options = null;

    /**
     * @param  (callable(string): void)|null  $writer  The default writer is error_log().
     * @param  SendState|null  $shared  Remembers the setup problems and the late lines for all the web requests. See shared().
     * @param  string  $app  A name of the app. Two apps of one user do not share their setup problems.
     */
    public function __construct(?callable $writer = null, private readonly ?SendState $shared = null, private readonly string $app = '')
    {
        $this->writer = $writer !== null
            ? Closure::fromCallable($writer)
            : static function (string $message): void {
                error_log($message);
            };
        $this->losesLateLines = $writer === null && PHP_SAPI === 'fpm-fcgi' && in_array(ini_get('error_log'), ['', false], true);
    }

    /**
     * Makes a logger for a problem that the SDK finds before it has a client.
     *
     * @param  (callable(string): void)|null  $writer
     */
    public static function withoutClient(?callable $writer = null, string $app = ''): self
    {
        return new self($writer, self::shared(), $app);
    }

    /**
     * The files that all the web requests of this server share. A process of
     * the CLI has its own output, so it needs none.
     */
    public static function shared(string $namespace = ''): ?SendState
    {
        return Sapi::isCli() ? null : new SendState(new FileStateStore(), $namespace);
    }

    /**
     * Never writes the key of these options. An error text of an HTTP library
     * can have the key.
     */
    public function hideKeyOf(Options $options): void
    {
        $this->options = $options;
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
     *
     * @param  string|null  $name  The name of the problem, when its message has a part that changes.
     */
    public function setup(string $message, ?string $name = null): void
    {
        $name ??= $message;
        if (isset($this->seen[$name])) {
            return;
        }
        $this->seen[$name] = true;
        if ($this->shared === null || $this->shared->once('log.' . sha1($this->app . '|' . $name), self::SETUP_SECONDS)) {
            $this->write($message);
        }
    }

    /**
     * Writes the message each time.
     */
    public function write(string $message): void
    {
        $key = (string) $this->options?->key;
        $line = strtr(substr($key === '' ? $message : str_replace($key, Scrubber::FILTERED, $message), 0, self::MAX_LENGTH), ["\r" => ' ', "\n" => ' ', "\0" => ' ', "\e" => ' ']);
        // The end of the response sends the headers. A page that is not
        // complete can also have its headers out. Then the line is only late.
        if ($this->losesLateLines && headers_sent() && $this->keep($line)) {
            return;
        }
        $this->print($line);
    }

    /**
     * Writes the lines that came too late in the requests before. Each line
     * goes into the log one time.
     */
    public function writeLateLines(): void
    {
        if (! $this->losesLateLines || $this->shared === null || headers_sent()) {
            return;
        }
        $lines = $this->lateLines();
        foreach ($lines as $id => $line) {
            if ($this->shared->once('late.' . $id, self::LATE_SECONDS)) {
                $this->print($line);
            }
        }
        if ($lines !== [] && $this->lateLines() === $lines) {
            $this->shared->remember('late', [], 1);
        }
    }

    private function keep(string $line): bool
    {
        if ($this->shared === null) {
            return false;
        }
        $lines = $this->lateLines();
        foreach ($lines as $kept) {
            if (str_starts_with($kept, $line)) {
                return true;
            }
        }
        $lines[bin2hex(random_bytes(8))] = $line . gmdate(' (Y-m-d H:i:s \U\T\C)', (int) Time::now());

        return $this->shared->remember('late', array_slice($lines, -self::MAX_LATE, null, true), self::LATE_SECONDS);
    }

    /**
     * @return array<string, string>
     */
    private function lateLines(): array
    {
        $value = $this->shared?->recall('late');

        return array_filter(is_array($value) ? $value : [], static fn(mixed $line, mixed $id): bool => is_string($line) && is_string($id), ARRAY_FILTER_USE_BOTH);
    }

    private function print(string $line): void
    {
        try {
            ($this->writer)('[mothtrap] ' . $line);
        } catch (\Throwable) {
        }
    }
}
