<?php

declare(strict_types=1);

namespace Mothtrap;

use Closure;
use ErrorException;
use Throwable;

/**
 * The three PHP handlers: uncaught exceptions, PHP errors and fatal errors at
 * shutdown. Each handler keeps the handler that the app had before.
 */
final class ErrorHandler
{
    /**
     * PHP ends the script after an E_USER_ERROR or an E_RECOVERABLE_ERROR that
     * no handler handles.
     */
    public const FATAL_TYPES = E_ERROR | E_PARSE | E_CORE_ERROR | E_CORE_WARNING | E_COMPILE_ERROR | E_COMPILE_WARNING | E_USER_ERROR | E_RECOVERABLE_ERROR;

    /** PHP can ask for a block of 64 KB when it calls a function for the first time. */
    private const RESERVED_BYTES = 128 * 1024;

    private const MEMORY_RAISE_BYTES = 5 * 1024 * 1024;

    private static ?self $instance = null;

    private ?string $reserved = null;

    /** @var callable|null */
    private $previousExceptionHandler = null;

    /** @var callable|null */
    private $previousErrorHandler = null;

    private bool $rethrown = false;

    /** @var array{string, string, int}|null The last PHP error that the SDK reported or skipped. */
    private ?array $knownError = null;

    private bool $finished = false;

    private function __construct(private Client $client) {}

    /**
     * Registers the handlers one time for each process. A second call only
     * changes the client.
     */
    public static function register(Client $client): self
    {
        if (self::$instance !== null) {
            self::$instance->client = $client;

            return self::$instance;
        }
        $handler = self::$instance = new self($client);
        $handler->reserved = str_repeat('x', self::RESERVED_BYTES);
        $handler->previousExceptionHandler = Host::ask(static fn(): ?callable => set_exception_handler($handler->handleException(...)));
        Host::ask($handler->registerErrorHandler(...));
        // The load of a class needs memory, and a full memory has none.
        class_exists(Quiet::class);
        self::atShutdown($client, $handler->handleShutdown(...), $handler->finishOnce(...));

        return $handler;
    }

    /**
     * PHP calls a handler only for the error types of its mask, and it does
     * not tell the mask of the handler of the app. If the SDK stands in front
     * of that handler, it can call it for an error that it did not ask for.
     * Such a handler often throws, and the app stops. So the SDK leaves the
     * handler of the app alone, unless the app gives error_types. The option
     * capture_error_types is not enough, because it tells what the SDK reports
     * and not what the older handler wants.
     */
    private function registerErrorHandler(): void
    {
        $options = $this->client->options;
        if ($options->errorTypes === 0 || ! function_exists('restore_error_handler')) {
            return;
        }
        $this->previousErrorHandler = set_error_handler($this->handleError(...), $options->errorTypes);
        if ($this->previousErrorHandler !== null && ! $options->hasErrorTypes) {
            $this->previousErrorHandler = null;
            restore_error_handler();
        }
    }

    /**
     * @return array{type: int, message: string, file: string, line: int, trace?: array<int, array<string, mixed>>}|null
     */
    private static function lastError(): ?array
    {
        return Host::ask(static fn(): ?array => error_get_last());
    }

    /**
     * @param  Closure(): void  $call
     * @param  Closure(): void  $last  The send. PHP runs it after the shutdown functions of the app, or at the end of the process when one of these functions ends the script.
     */
    private static function atShutdown(Client $client, Closure $call, Closure $last): void
    {
        if (function_exists('register_shutdown_function')) {
            AtExit::run($last);
            register_shutdown_function(static function () use ($call, $last): void {
                $call();
                AtExit::run($last);
                register_shutdown_function($last);
            });

            return;
        }
        $client->logger()->setup('This host disables the PHP function register_shutdown_function(), so the SDK sends the last events of a process only when the app calls flush().');
    }

    /**
     * Registers only the shutdown flush, with no error handler.
     */
    public static function registerFlush(Client $client): void
    {
        $isFinished = false;
        self::atShutdown($client, static function (): void {}, static function () use ($client, &$isFinished): void {
            if (! $isFinished) {
                $isFinished = true;
                self::finish($client);
            }
        });
    }

    public function handleException(Throwable $exception): void
    {
        // The app handles its crash before the SDK opens a connection. The
        // shutdown handler sends the event.
        $this->client->holdAutoFlush();
        $this->client->captureException($exception, ['type' => 'php.exception_handler', 'handled' => false]);
        $this->client->releaseAutoFlush();
        $previous = $this->previousExceptionHandler;
        if ($previous !== null) {
            $previous($exception);

            return;
        }
        // No handler of the app: PHP prints the error and ends the script as
        // it does with no handler. The shutdown handler skips this error.
        $this->rethrown = true;

        throw $exception;
    }

    public function handleError(int $level, string $message, string $file = '', int $line = 0): bool
    {
        if ((Host::ask(static fn(): int => error_reporting(), 0) & $level) !== 0) {
            if (($this->client->options->captureErrorTypes & $level) !== 0) {
                $exception = new ErrorException($message, 0, $level, $file, $line);
                $this->client->captureException($exception, ['type' => 'php.error_handler', 'handled' => false], self::errorLevel($level));
                $this->knownError = [$message, $file, $line];
            } else {
                $this->client->addBreadcrumb(
                    sprintf('%s: %s in %s:%d', Event\EventFactory::errorName($level), $message, $file, $line),
                    'php.error',
                    'error',
                    self::errorLevel($level),
                );
            }
        }
        if ($this->previousErrorHandler !== null) {
            // For PHP, only false means that the handler did not handle the error.
            return ($this->previousErrorHandler)($level, $message, $file, $line) !== false;
        }

        return false;
    }

    public function handleShutdown(): void
    {
        // Free the reserved memory, so the SDK can build the event of a
        // memory fatal error.
        if ($this->reserved !== null) {
            $this->reserved = null;
        }
        $this->captureFatalError();
    }

    private function captureFatalError(): void
    {
        $error = self::lastError();
        if ($error === null || ($error['type'] & self::FATAL_TYPES) === 0) {
            return;
        }
        $isKnown = $this->knownError === [$error['message'], $error['file'], $error['line']];
        $this->knownError = [$error['message'], $error['file'], $error['line']];
        if ($isKnown || $this->client->wasFatalErrorCaptured($error['message'], $error['file'], $error['line'])) {
            return;
        }
        if ($this->rethrown && str_starts_with($error['message'], 'Uncaught ')) {
            // PHP prints the exception that handleException() reported.
            $this->rethrown = false;

            return;
        }
        if (str_contains($error['message'], 'Allowed memory size')) {
            Host::ask($this->raiseMemoryLimit(...));
        }
        $this->client->captureEvent($this->client->eventFactory()->fromFatalError(
            $error['message'],
            $error['file'],
            $error['line'],
            $error['type'],
            // PHP 8.5 and later.
            $error['trace'] ?? [],
        ));
    }

    /**
     * A shutdown function and the objects of AtExit call this method. Only the
     * first call works, so the SDK does not use its 2 seconds two times.
     */
    private function finishOnce(): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        // A shutdown function of the app can end with an uncaught exception.
        $this->captureFatalError();
        self::finish($this->client);
    }

    private static function finish(Client $client): void
    {
        self::finishResponse($client);
        $client->flush();
        $client->end();
    }

    /**
     * Ends the work for the user before the SDK sends. PHP holds the lock of
     * the session until the end of the script, and the next request of the
     * same user waits for this lock. So the SDK writes and closes the session
     * first. With no event to send, it changes nothing.
     *
     * PHP runs the destructors of the last objects after this function, and
     * a value that a destructor puts into $_SESSION is then lost. An app that
     * does this sets flush_after_response to false.
     */
    private static function finishResponse(Client $client): void
    {
        if ($client->pending() === 0 || ! $client->options->flushAfterResponse) {
            return;
        }
        try {
            if (session_status() === PHP_SESSION_ACTIVE) {
                call_user_func(session_write_close(...));
            }
        } catch (Throwable) {
            // The session handler of the app failed. PHP writes the session
            // again at the end of the script.
        }
        if (PHP_SAPI === 'fpm-fcgi' && function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
    }

    private function raiseMemoryLimit(): void
    {
        $limit = (string) ini_get('memory_limit');
        if ($limit === '' || $limit === '-1') {
            return;
        }
        $bytes = self::bytes($limit);
        if ($bytes > 0) {
            Quiet::run(static fn(): string|false => ini_set('memory_limit', (string) ($bytes + self::MEMORY_RAISE_BYTES)));
        }
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        $unit = strtolower(substr($value, -1));
        $number = (int) $value;

        return match ($unit) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    private static function errorLevel(int $type): Level
    {
        return match (true) {
            ($type & (E_DEPRECATED | E_USER_DEPRECATED | E_NOTICE | E_USER_NOTICE)) !== 0 => Level::Info,
            ($type & (E_WARNING | E_USER_WARNING | E_CORE_WARNING | E_COMPILE_WARNING)) !== 0 => Level::Warning,
            default => Level::Error,
        };
    }
}
