<?php

declare(strict_types=1);

namespace Mothtrap;

use ErrorException;
use Throwable;

/**
 * The three PHP handlers: uncaught exceptions, PHP errors and fatal errors at
 * shutdown. Each handler keeps the handler that the app had before.
 */
final class ErrorHandler
{
    public const FATAL_TYPES = E_ERROR | E_PARSE | E_CORE_ERROR | E_CORE_WARNING | E_COMPILE_ERROR | E_COMPILE_WARNING;

    private const RESERVED_BYTES = 16 * 1024;

    private const MEMORY_RAISE_BYTES = 5 * 1024 * 1024;

    private static ?self $instance = null;

    private ?string $reserved = null;

    /** @var callable|null */
    private $previousExceptionHandler = null;

    /** @var callable|null */
    private $previousErrorHandler = null;

    private bool $rethrown = false;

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
        $handler->previousExceptionHandler = set_exception_handler($handler->handleException(...));
        $handler->previousErrorHandler = set_error_handler($handler->handleError(...), $client->options->errorTypes);
        register_shutdown_function($handler->handleShutdown(...));

        return $handler;
    }

    /**
     * Registers only the shutdown flush, with no error handler.
     */
    public static function registerFlush(Client $client): void
    {
        register_shutdown_function(static function () use ($client): void {
            // A second shutdown function runs after the shutdown functions of
            // the app, so the SDK sends after them.
            register_shutdown_function(static fn() => self::finish($client));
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
        if ((error_reporting() & $level) !== 0) {
            if (($this->client->options->captureErrorTypes & $level) !== 0) {
                $exception = new ErrorException($message, 0, $level, $file, $line);
                $this->client->captureException($exception, ['type' => 'php.error_handler', 'handled' => false], self::errorLevel($level));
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
            return (bool) ($this->previousErrorHandler)($level, $message, $file, $line);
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
        $error = error_get_last();
        if ($error !== null && ($error['type'] & self::FATAL_TYPES) !== 0) {
            $isUncaught = str_starts_with($error['message'], 'Uncaught ');
            if (! ($this->rethrown && $isUncaught)) {
                if (str_contains($error['message'], 'Allowed memory size')) {
                    $this->raiseMemoryLimit();
                }
                $this->client->captureEvent($this->client->eventFactory()->fromFatalError(
                    $error['message'],
                    $error['file'],
                    $error['line'],
                    $error['type'],
                ));
            }
        }
        // Send after the shutdown functions of the app.
        $client = $this->client;
        register_shutdown_function(static fn() => self::finish($client));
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
