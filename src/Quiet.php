<?php

declare(strict_types=1);

namespace Mothtrap;

use Closure;

/**
 * Runs code that can make a PHP warning, for example the read of a file that
 * another process removes at the same moment. The operator "@" does not stop
 * the error handler of the app: PHP still calls it. Such a handler can throw,
 * or write a log line. So the SDK puts its own handler in front of it.
 *
 * @internal
 */
final class Quiet
{
    /**
     * @template T
     *
     * @param  Closure(): T  $call
     * @param  string|null  $warning  Gets the text of the last warning.
     * @return T
     */
    public static function run(Closure $call, ?string &$warning = null): mixed
    {
        if (! function_exists('set_error_handler') || ! function_exists('restore_error_handler')) {
            return $call();
        }
        set_error_handler(static function (int $type, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}
