<?php

declare(strict_types=1);

namespace Mothtrap\Event;

use Mothtrap\Level;
use Mothtrap\Options;
use Mothtrap\Scrubber;
use Mothtrap\Serializer;
use Mothtrap\Time;
use Throwable;

/**
 * Builds the event of PROTOCOL.md, section 10, from an exception or a message.
 */
final class EventFactory
{
    public const MAX_EXCEPTIONS = 10;

    private readonly StacktraceBuilder $stacktrace;

    private readonly ?Scrubber $scrubber;

    public function __construct(private readonly Options $options)
    {
        $this->stacktrace = new StacktraceBuilder($options);
        $this->scrubber = $options->scrub ? new Scrubber($options->scrubFields) : null;
    }

    public function stacktrace(): StacktraceBuilder
    {
        return $this->stacktrace;
    }

    /**
     * @param  array{type: string, handled?: bool, synthetic?: bool, data?: array<string, mixed>}  $mechanism
     * @return array<string, mixed>
     */
    public function fromThrowable(Throwable $throwable, array $mechanism, Level $level = Level::Error): array
    {
        $exceptions = [];
        $seen = [];
        for ($current = $throwable; $current !== null && count($exceptions) < self::MAX_EXCEPTIONS; $current = $current->getPrevious()) {
            $id = spl_object_id($current);
            if (isset($seen[$id])) {
                break;
            }
            $seen[$id] = true;
            $exception = [
                'type' => $current::class,
                'message' => Serializer::cut($current->getMessage(), 8192),
                'frames' => $this->stacktrace->fromThrowable($current),
            ];
            if ($current === $throwable) {
                $exception['mechanism'] = $mechanism;
            } else {
                $exception['mechanism'] = ['type' => 'chained', 'handled' => $mechanism['handled'] ?? true];
            }
            if ($exception['message'] === '') {
                unset($exception['message']);
            }
            $exceptions[] = $exception;
        }

        return $this->base($level) + ['exceptions' => $exceptions];
    }

    /**
     * Builds a message event. A placeholder such as {order} in the template
     * takes its value from $params.
     *
     * @param  array<array-key, mixed>  $params
     * @return array<string, mixed>
     */
    public function fromMessage(string $template, Level $level = Level::Info, array $params = []): array
    {
        // A placeholder with a sensitive name gets [Filtered], not its value
        // (audit P4).
        if ($this->scrubber !== null) {
            foreach ($params as $name => $value) {
                if (is_string($name) && $this->scrubber->isSensitive($name)) {
                    $params[$name] = Scrubber::FILTERED;
                }
            }
        }
        $message = ['formatted' => Serializer::cut(self::interpolate($template, $params), 8192)];
        $used = self::placeholderValues($template, $params);
        if ($used !== null) {
            $message['template'] = Serializer::cut($template, 8192);
            $message['params'] = Serializer::value($used, 3);
        }
        $event = $this->base($level) + ['message' => $message];
        if ($this->options->attachStacktrace) {
            $frames = $this->stacktrace->fromCurrentStack();
            if ($frames !== []) {
                $event['stacktrace'] = ['frames' => $frames];
            }
        }

        return $event;
    }

    /**
     * A fatal error that PHP found at shutdown (PROTOCOL.md: mechanism
     * php.shutdown, synthetic true).
     *
     * @return array<string, mixed>
     */
    public function fromFatalError(string $message, string $file, int $line, int $type): array
    {
        $frames = $this->stacktrace->build($file, $line, []);

        return $this->base(Level::Fatal) + [
            'exceptions' => [[
                'type' => self::errorName($type),
                'message' => Serializer::cut($message, 8192),
                'mechanism' => ['type' => 'php.shutdown', 'handled' => false, 'synthetic' => true],
                'frames' => $frames,
            ]],
        ];
    }

    public static function errorName(int $type): string
    {
        return match ($type) {
            E_ERROR => 'E_ERROR',
            E_WARNING => 'E_WARNING',
            E_PARSE => 'E_PARSE',
            E_NOTICE => 'E_NOTICE',
            E_CORE_ERROR => 'E_CORE_ERROR',
            E_CORE_WARNING => 'E_CORE_WARNING',
            E_COMPILE_ERROR => 'E_COMPILE_ERROR',
            E_COMPILE_WARNING => 'E_COMPILE_WARNING',
            E_USER_ERROR => 'E_USER_ERROR',
            E_USER_WARNING => 'E_USER_WARNING',
            E_USER_NOTICE => 'E_USER_NOTICE',
            E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
            E_DEPRECATED => 'E_DEPRECATED',
            E_USER_DEPRECATED => 'E_USER_DEPRECATED',
            default => 'E_UNKNOWN',
        };
    }

    /**
     * @param  array<array-key, mixed>  $params
     */
    public static function interpolate(string $template, array $params): string
    {
        if ($params === [] || ! str_contains($template, '{')) {
            return $template;
        }

        return (string) preg_replace_callback(
            '/\{([A-Za-z0-9_.]+)\}/',
            static function (array $match) use ($params): string {
                if (! array_key_exists($match[1], $params)) {
                    return $match[0];
                }

                return self::stringify($params[$match[1]]);
            },
            $template,
        );
    }

    /**
     * The values of the placeholders, in their order in the template. Null
     * when the template has no placeholder with a value.
     *
     * @param  array<array-key, mixed>  $params
     * @return list<mixed>|null
     */
    private static function placeholderValues(string $template, array $params): ?array
    {
        if ($params === [] || preg_match_all('/\{([A-Za-z0-9_.]+)\}/', $template, $matches) === 0) {
            return null;
        }
        $values = [];
        foreach ($matches[1] as $name) {
            if (array_key_exists($name, $params)) {
                $values[] = $params[$name];
            }
        }

        return $values === [] ? null : $values;
    }

    private static function stringify(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            $value instanceof \Stringable => (string) $value,
            $value instanceof \DateTimeInterface => $value->format(\DateTimeInterface::RFC3339),
            is_object($value) => '[' . $value::class . ']',
            default => '[' . gettype($value) . ']',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function base(Level $level): array
    {
        $event = [
            'timestamp' => Time::format(microtime(true)),
            'level' => $level->value,
            'platform' => 'php',
        ];
        if ($this->options->serverName !== null) {
            $event['server_name'] = Serializer::cut($this->options->serverName, 256);
        }
        if ($this->options->release !== null) {
            $event['release'] = Serializer::cut($this->options->release, 200);
        }
        if ($this->options->dist !== null) {
            $event['dist'] = Serializer::cut($this->options->dist, 64);
        }
        $event['environment'] = Serializer::cut($this->options->environment, 64);
        $event['contexts'] = [
            'runtime' => ['name' => 'php', 'version' => PHP_VERSION, 'sapi' => PHP_SAPI],
            'os' => ['name' => PHP_OS_FAMILY, 'version' => php_uname('r')],
        ];

        return $event;
    }
}
