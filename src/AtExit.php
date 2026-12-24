<?php

declare(strict_types=1);

namespace Mothtrap;

use Closure;
use Throwable;

/**
 * Runs the last work of the SDK when PHP destroys its objects. When a shutdown
 * function calls exit() or throws, PHP does not run the shutdown functions
 * after it, but it still runs the destructors.
 *
 * @internal
 */
final class AtExit
{
    /**
     * @param  Closure(): void  $call
     */
    private function __construct(private readonly Closure $call) {}

    /**
     * A fatal error turns off the destructor of each object that exists. So
     * the caller also uses this method after the fatal error.
     *
     * @param  Closure(): void  $call  It can run more than one time.
     */
    public static function run(Closure $call): void
    {
        /** @var list<self> $objects PHP keeps a static value until the end of the process. */
        static $objects = [];
        $objects[] = new self($call);
    }

    public function __destruct()
    {
        try {
            ($this->call)();
        } catch (Throwable) {
            // PHP ends. An exception here only hides the error of the app.
        }
    }
}
