<?php

declare(strict_types=1);

namespace Mothtrap\Event;

use ErrorException;
use Mothtrap\Options;
use Mothtrap\Scrubber;
use Mothtrap\Serializer;
use Throwable;

/**
 * Builds the frames of an exception, newest first (PROTOCOL.md, section 10).
 *
 * A PHP trace names each frame with the function that its line calls. The
 * protocol names each frame with the function that holds its line. So the
 * builder moves each name to the next newer frame: the throw frame gets the
 * function that threw, and the oldest frame (the main script) gets no
 * function.
 */
final class StacktraceBuilder
{
    public const MAX_FRAMES = 250;

    /** A longer stack keeps its newest 200 and its oldest 50 frames, as on the server. */
    private const NEWEST_FRAMES = 200;

    public const INTERNAL_FILE = '<internal>';

    public function __construct(
        private readonly Options $options,
        private readonly SourceReader $source = new SourceReader(),
        private readonly ?Scrubber $scrubber = null,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function fromThrowable(Throwable $throwable): array
    {
        $trace = $throwable->getTrace();
        if ($throwable instanceof ErrorException && $throwable->getSeverity() !== E_ERROR) {
            $trace = self::withoutErrorHandler($throwable, $trace);
        }

        return $this->build($throwable->getFile(), $throwable->getLine(), $trace);
    }

    /**
     * An error handler often changes a PHP warning into an ErrorException with
     * the place of the warning. The trace then starts in the error handler,
     * and the handler looks like the function that holds the warning. PHP
     * called the handler at the place of the warning, so the builder removes
     * the entries before and at this place.
     *
     * An ErrorException with the severity E_ERROR comes from the code of the
     * app: PHP gives no E_ERROR to a handler, and it is the default severity.
     *
     * @param  array<int, array<string, mixed>>  $trace
     * @return array<int, array<string, mixed>>
     */
    private static function withoutErrorHandler(ErrorException $exception, array $trace): array
    {
        foreach (array_values($trace) as $index => $entry) {
            if (($entry['file'] ?? null) === $exception->getFile() && ($entry['line'] ?? null) === $exception->getLine()) {
                return array_slice($trace, $index + 1);
            }
        }

        return $trace;
    }

    /**
     * Builds the frames of the current call stack. The frames of the SDK are
     * not part of the result.
     *
     * @return list<array<string, mixed>>
     */
    public function fromCurrentStack(): array
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
        $sdkDir = dirname(__DIR__);
        while ($trace !== [] && str_starts_with((string) ($trace[0]['file'] ?? ''), $sdkDir)) {
            array_shift($trace);
        }
        if ($trace === []) {
            return [];
        }
        $first = array_shift($trace);

        return $this->build((string) ($first['file'] ?? self::INTERNAL_FILE), (int) ($first['line'] ?? 0), $trace);
    }

    /**
     * @param  array<int, array<string, mixed>>  $trace  The trace of getTrace() or debug_backtrace().
     * @return list<array<string, mixed>>
     */
    public function build(string $file, int $line, array $trace): array
    {
        $trace = array_values($trace);
        $frames = [];
        // The throw frame: the place of the throw, in the function of trace[0].
        $frames[] = $this->frame($file, $line, $trace[0] ?? null);
        // Entry N of the trace is frame N + 1. The builder skips the middle of a
        // long stack before it reads source lines and arguments.
        $count = count($trace);
        $skipTo = $count + 1 > self::MAX_FRAMES ? $count - (self::MAX_FRAMES - self::NEWEST_FRAMES) : 0;
        for ($index = 0; $index < $count; $index++) {
            if ($index === self::NEWEST_FRAMES - 1 && $skipTo > $index) {
                $index = $skipTo;
            }
            $entry = $trace[$index];
            $frames[] = $this->frame(
                isset($entry['file']) && is_string($entry['file']) ? $entry['file'] : null,
                isset($entry['line']) && is_int($entry['line']) ? $entry['line'] : 0,
                $trace[$index + 1] ?? null,
                $entry,
            );
        }

        return $frames;
    }

    /**
     * @param  array<string, mixed>|null  $holder  The trace entry whose function holds this line.
     * @param  array<string, mixed>|null  $callSite  The trace entry of the call on this line (for the arguments).
     * @return array<string, mixed>
     */
    private function frame(?string $file, int $line, ?array $holder, ?array $callSite = null): array
    {
        $frame = [];
        $function = $holder === null ? null : $this->functionName($holder);
        if ($function !== null) {
            $frame['function'] = $function;
        }

        if ($file === null || $file === '') {
            $frame['file'] = self::INTERNAL_FILE;

            return $frame;
        }

        $frame['file'] = $this->relativePath($file);
        $frame['abs_path'] = Serializer::cut($file, 1024);
        if ($line >= 1) {
            $frame['line'] = $line;
            $context = $this->source->context($file, $line, $this->options->contextLines);
            if ($context !== null) {
                $frame['context'] = $context;
            }
        }

        $inApp = $this->inApp($file);
        if ($inApp !== null) {
            $frame['in_app'] = $inApp;
        }

        if ($this->options->includeFrameVars && $callSite !== null && isset($callSite['args']) && is_array($callSite['args'])) {
            $vars = [];
            foreach (array_values($callSite['args']) as $index => $argument) {
                $vars[(string) $index] = Serializer::value($argument, 3, $this->scrubber);
            }
            if ($vars !== []) {
                $frame['vars'] = $vars;
            }
        }

        return $frame;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function functionName(array $entry): ?string
    {
        $function = isset($entry['function']) && is_string($entry['function']) ? $entry['function'] : null;
        if ($function === null || $function === '') {
            return null;
        }
        $class = isset($entry['class']) && is_string($entry['class']) ? $entry['class'] : null;
        if ($class !== null && str_contains($class, "\0")) {
            // An anonymous class: "class@anonymous\0/path/file.php:3$0".
            $class = substr($class, 0, (int) strpos($class, "\0"));
        }
        $name = $class !== null ? $class . '::' . $function : $function;

        return Serializer::cut($this->closureName($name), 1024);
    }

    /**
     * PHP 8.4 puts the place of a closure into its name, for example
     * {closure:/srv/app/releases/42/routes/web.php:13}. The deploy folder
     * changes with each release, so the SDK makes the path relative to the
     * project root: {closure:routes/web.php:13}.
     */
    private function closureName(string $name): string
    {
        $root = $this->options->projectRoot;
        if ($root === null || ! str_contains($name, '{closure:')) {
            return $name;
        }

        return str_replace(rtrim($root, '/\\') . DIRECTORY_SEPARATOR, '', $name);
    }

    private function relativePath(string $path): string
    {
        $root = $this->options->projectRoot;
        if ($root !== null) {
            $prefix = rtrim($root, '/\\') . DIRECTORY_SEPARATOR;
            if (str_starts_with($path, $prefix)) {
                return Serializer::cut(substr($path, strlen($prefix)), 1024);
            }
        }

        return Serializer::cut($path, 1024);
    }

    /**
     * The in-app hint. The SDK sends in_app only when the app set an
     * explicit rule (PROTOCOL.md, section 10). Else the server rule applies.
     */
    private function inApp(string $path): ?bool
    {
        foreach ($this->options->inAppExclude as $prefix) {
            if ($this->matches($path, $prefix)) {
                return false;
            }
        }
        foreach ($this->options->inAppInclude as $prefix) {
            if ($this->matches($path, $prefix)) {
                return true;
            }
        }

        return null;
    }

    private function matches(string $path, string $prefix): bool
    {
        if (str_starts_with($path, $prefix)) {
            return true;
        }
        $root = $this->options->projectRoot;
        if ($root !== null && ! str_starts_with($prefix, '/')) {
            return str_starts_with($path, rtrim($root, '/\\') . DIRECTORY_SEPARATOR . ltrim($prefix, '/\\'));
        }

        return false;
    }
}
