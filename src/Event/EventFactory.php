<?php

declare(strict_types=1);

namespace Mothtrap\Event;

use Mothtrap\Host;
use Mothtrap\Level;
use Mothtrap\ModelKeys;
use Mothtrap\Options;
use Mothtrap\Scrubber;
use Mothtrap\Serializer;
use Mothtrap\Time;
use PDOException;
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
        $this->scrubber = $options->scrub ? new Scrubber($options->scrubFields, $options->scrubAllow) : null;
        $this->stacktrace = new StacktraceBuilder($options, new SourceReader($this->scrubber), $this->scrubber);
    }

    public function stacktrace(): StacktraceBuilder
    {
        return $this->stacktrace;
    }

    /**
     * Builds the list of exceptions with the rules of protocol 1.3 (PROTOCOL.md,
     * section 10, "Linked exceptions and exception groups"). The caught
     * exception is first. Each getPrevious() exception follows it, with the
     * source "previous" and the position of its parent. PHP has no exception
     * groups, so the tree is a chain.
     *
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
            $position = count($exceptions);
            $exception = [
                'type' => Serializer::className($current),
                'message' => Serializer::cut($current->getMessage(), 8192, $this->scrubber),
                'frames' => $this->stacktrace->fromThrowable($current),
            ];
            if ($position === 0) {
                $exception['mechanism'] = $mechanism;
            } else {
                $exception['mechanism'] = [
                    'type' => 'chained',
                    'handled' => $mechanism['handled'] ?? true,
                    'source' => 'previous',
                    'exception_id' => $position,
                    'parent_id' => $position - 1,
                ];
            }
            if ($exception['message'] === '') {
                unset($exception['message']);
            }
            $exceptions[] = $exception;
        }
        // With one exception, the event has no ids (protocol 1.3).
        if (count($exceptions) > 1) {
            $exceptions[0]['mechanism']['exception_id'] = 0;
        }

        // For example the order id, but also the name or the phone of a person.
        $public = $this->options->sendExceptionProperties ? Host::ask(fn(): array => Serializer::publicScalars($throwable, $this->scrubber), []) : [];

        $context = $public + self::codes($throwable);

        return $this->base($level, $context === [] ? [] : ['exception' => $context]) + ['exceptions' => $exceptions];
    }

    /**
     * The code of an exception and the SQLSTATE of a database error. PHP does
     * not let a class change getCode(), so this runs no code of the app.
     *
     * @return array<string, int|string>
     */
    private static function codes(Throwable $throwable): array
    {
        // An exception can put any value in its code.
        /** @var mixed $code */
        $code = $throwable->getCode();
        $codes = (is_int($code) || (is_string($code) && $code !== '' && strlen($code) <= 64)) && $code !== 0 && $code !== '0' ? ['code' => $code] : [];
        if ($throwable instanceof PDOException) {
            $info = get_mangled_object_vars($throwable)['errorInfo'] ?? null;
            $state = is_array($info) ? $info[0] ?? $code : $code;
            if (is_string($state) && preg_match('/^[0-9A-Z]{5}$/D', $state) === 1 && $state !== '00000') {
                $codes['sqlstate'] = $state;
            }
        }

        return $codes;
    }

    /**
     * Builds a message event. A placeholder such as {order} in the template
     * takes its value from $params.
     *
     * @param  array<array-key, mixed>  $params
     * @param  string|null  $formatted  The result of formatted(), when the caller has it.
     * @return array<string, mixed>
     */
    public function fromMessage(string $template, Level $level = Level::Info, array $params = [], ?string $formatted = null): array
    {
        $params = $this->safeParams($template, $params);
        $message = ['formatted' => Serializer::cut($formatted ?? self::interpolate($template, $params, $this->scrubber), 8192, $this->scrubber)];
        $used = self::placeholderValues($template, $params);
        if ($used !== null) {
            $message['template'] = Serializer::cut($template, 8192, $this->scrubber);
            $message['params'] = Serializer::value($used, 3, $this->scrubber);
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
     * The template with the values of its placeholders.
     *
     * @internal
     *
     * @param  array<array-key, mixed>  $params
     */
    public function formatted(string $template, array $params): string
    {
        return self::interpolate($template, $this->safeParams($template, $params), $this->scrubber);
    }

    /**
     * A placeholder with a sensitive name gets [Filtered], not its value
     * (audit P4). With no placeholder, the SDK does not read the values.
     *
     * @param  array<array-key, mixed>  $params
     * @return array<array-key, mixed>
     */
    private function safeParams(string $template, array $params): array
    {
        if ($this->scrubber === null || ! str_contains($template, '{')) {
            return $params;
        }
        foreach ($params as $name => $value) {
            if (is_string($name) && $this->scrubber->isSecret($name, $value)) {
                $params[$name] = Scrubber::FILTERED;
            }
        }

        return $params;
    }

    /**
     * A fatal error that PHP found at shutdown (PROTOCOL.md: mechanism
     * php.shutdown, synthetic true).
     *
     * @param  array<int, array<string, mixed>>  $trace  The trace of error_get_last(). PHP 8.5 and later give it for most fatal errors.
     * @return array<string, mixed>
     */
    public function fromFatalError(string $message, string $file, int $line, int $type, array $trace = []): array
    {
        $frames = $this->stacktrace->build($file, $line, $trace);

        return $this->base(Level::Fatal) + [
            'exceptions' => [[
                'type' => self::errorName($type),
                'message' => Serializer::cut($message, 8192, $this->scrubber),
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
    public static function interpolate(string $template, array $params, ?Scrubber $scrubber = null): string
    {
        if ($params === [] || ! str_contains($template, '{')) {
            return $template;
        }

        return preg_replace_callback(
            '/\{([A-Za-z0-9_.]+)\}/',
            static function (array $match) use ($params, $scrubber): string {
                if (! array_key_exists($match[1], $params)) {
                    return $match[0];
                }

                return self::stringify($params[$match[1]], $scrubber);
            },
            $template,
        ) ?? $template;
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

    /**
     * The app puts the object in the text of the message, so its __toString()
     * runs. A model, a collection and a paginator read data or render a view
     * there, so they give their class name.
     */
    private static function text(\Stringable $value): string
    {
        if (! $value instanceof \Traversable && ! Serializer::isModel($value)) {
            try {
                return (string) $value;
            } catch (\Throwable) {
                // The event is more important than this text.
            }
        }

        return '[' . Serializer::className($value) . ']';
    }

    private static function stringify(mixed $value, ?Scrubber $scrubber): string
    {
        $value = $value instanceof ModelKeys ? $value->value : $value;

        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            $value instanceof \Throwable => Serializer::throwableText($value, scrubber: $scrubber),
            $value instanceof \Stringable => self::text($value),
            $value instanceof \DateTimeInterface => \DateTimeImmutable::createFromInterface($value)->format(\DateTimeInterface::RFC3339),
            is_object($value) => '[' . Serializer::className($value) . ']',
            default => '[' . gettype($value) . ']',
        };
    }

    /**
     * @param  array<string, array<string, mixed>>  $contexts
     * @return array<string, mixed>
     */
    private function base(Level $level, array $contexts = []): array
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
            'os' => array_filter(['name' => PHP_OS_FAMILY, 'version' => Host::ask(static fn(): string => php_uname('r'))]),
        ] + $contexts;

        return $event;
    }
}
