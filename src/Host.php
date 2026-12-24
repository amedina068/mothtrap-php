<?php

declare(strict_types=1);

namespace Mothtrap;

use Closure;
use Error;

/**
 * Reads facts about the host. The setting disable_functions of PHP can turn
 * off each of these functions, and a call of such a function throws an Error.
 * The SDK then continues without the fact.
 *
 * @internal
 */
final class Host
{
    /**
     * Runs the call. If PHP does not have a function of the call, it gives
     * $missing.
     *
     * @template T
     * @template M
     *
     * @param  Closure(): T  $call
     * @param  M  $missing
     * @return T|M
     */
    public static function ask(Closure $call, mixed $missing = null): mixed
    {
        try {
            return $call();
        } catch (Error) {
            return $missing;
        }
    }

    /**
     * The id of this process, or 0 when PHP cannot tell it. With 0, the SDK
     * does not see a fork.
     */
    public static function processId(): int
    {
        return (int) self::ask(static fn(): int|false => getmypid(), 0);
    }

    /**
     * An environment variable, or null when it is not set or empty.
     */
    public static function env(string $name): ?string
    {
        $value = self::ask(static fn(): string|false => getenv($name), $_SERVER[$name] ?? null);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The temporary folder of the system.
     */
    public static function temporaryFolder(): string
    {
        return self::ask(static fn(): string => sys_get_temp_dir(), '/tmp');
    }
}
