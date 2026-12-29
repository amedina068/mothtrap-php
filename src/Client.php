<?php

declare(strict_types=1);

namespace Mothtrap;

use Closure;
use ErrorException;
use Mothtrap\Event\EventArray;
use Mothtrap\Event\EventFactory;
use Mothtrap\Event\RequestCollector;
use Mothtrap\Scrub\Budget;
use Mothtrap\Transport\FileStateStore;
use Mothtrap\Transport\HttpTransport;
use Mothtrap\Transport\LossLog;
use Mothtrap\Transport\MemoryStateStore;
use Mothtrap\Transport\NullTransport;
use Mothtrap\Transport\SendResult;
use Mothtrap\Transport\SendState;
use Mothtrap\Transport\TransportInterface;
use Throwable;
use WeakMap;

/**
 * The client captures events, keeps them in a buffer and sends them in
 * batches. Each public method catches its own errors: the SDK never throws
 * into the app.
 *
 * @phpstan-type EventProcessor Closure(array<mixed>, ?Throwable): (array<mixed>|null)
 */
final class Client
{
    public const MAX_EVENT_BYTES = 1024 * 1024;

    /** Each group of data that the SDK adds has this many bytes or fewer, so the buffer keeps its room for events. */
    private const MAX_ADDED_BYTES = 128 * 1024;

    private const REMOVED = 'The SDK removed this data because it was too large.';

    public const WORKER_MAX_ITEMS = 50;

    public const WORKER_MAX_BYTES = 1024 * 1024;

    public const WORKER_MAX_SECONDS = 5.0;

    private const MAX_SCRUBBED_LINES = 2000;

    private readonly TransportInterface $transport;

    private readonly EventFactory $events;

    private readonly Scrubber $scrubber;

    /** The user has its own rules, also with the option scrub set to false. */
    private ?Scrubber $userScrubber = null;

    private readonly ReportRules $rules;

    private readonly SdkLogger $logger;

    private readonly SendState $state;

    private readonly LossLog $losses;

    private Scope $scope;

    /** @var list<Scope> */
    private array $scopeStack = [];

    /** @var list<EventProcessor> */
    private array $processors = [];

    /** @var WeakMap<Throwable, true> */
    private WeakMap $captured;

    /** @var array{string, string, int}|null The last captured ErrorException for a PHP error that can end the script. */
    private ?array $fatalError = null;

    /** @var list<array{type: string, id: string, data: array<mixed>}> */
    private array $buffer = [];

    /** @var list<float> The Unix time of each item of the buffer. */
    private array $bufferTimes = [];

    private int $bufferBytes = 0;

    /** True after a drop, when the space left is too small for an event of the usual size. */
    private bool $full = false;

    /** The size of the last event that measure() saw. */
    private int $eventBytes = 0;

    private ?float $bufferSince = null;

    /** @var array<array-key, string> Each source line of the last events, with its scrubbed text. */
    private array $scrubbedLines = [];

    /** @var list<string> */
    private array $integrations = [];

    private ?string $lastEventId = null;

    /** True while captureEvent() runs. A capture inside it is dropped (audit P10). */
    private bool $busy = false;

    /**
     * True while the transport sends. A capture inside it is dropped, for
     * example when the logger of the app sends the log line of the SDK back
     * to the SDK.
     */
    private bool $sending = false;

    /**
     * The places of the data that the SDK adds to the current event, in groups.
     * This data goes away first when the event is too large.
     *
     * @var list<list<non-empty-list<string>>>
     */
    private array $added = [];

    /** Why the SDK is off, for the option debug. */
    private string $offCause = 'the option enabled is false';

    /** True while the SDK writes a debug line. A logger can capture again. */
    private bool $explaining = false;

    /** The number of holdAutoFlush() calls with no releaseAutoFlush(). */
    private int $holds = 0;

    /** The process that filled the buffer. */
    private int $processId;

    public function __construct(public readonly Options $options)
    {
        $this->processId = Host::processId();
        // Two apps that share one cache must not share the state (audit P11).
        $namespace = $options->url !== null && $options->key !== null ? sha1($options->url . '|' . $options->key) : '';
        // The transport of an app, for example MemoryTransport, has no outage.
        $store = $options->stateStore ?? ($options->transport !== null ? new MemoryStateStore() : new FileStateStore());
        $this->state = new SendState($store, $namespace, $options->outagePause);
        // Without a URL or a key, the folder of the app names the app.
        $this->logger = new SdkLogger($options->logger, SdkLogger::shared($namespace), $options->projectRoot ?? (string) Host::ask(static fn(): string|false => getcwd()));
        $this->logger->hideKeyOf($options);
        $this->losses = new LossLog($this->state, $this->logger, $options->host(), $options->isLongProcess());
        foreach ($options->deprecatedEnv as $name) {
            $this->logger->setup($name . ' is deprecated. Rename it to MOTHTRAP_' . substr($name, strlen('RUSTYBAR_')) . '.');
        }
        foreach ($options->problems as $problem) {
            $this->logger->setup($problem);
        }
        $this->rules = new ReportRules($options);
        $this->events = new EventFactory($options);
        $this->scrubber = new Scrubber($options->scrubFields, $options->scrubAllow);
        $this->scope = new Scope($options->maxBreadcrumbs);
        $this->captured = new WeakMap();
        $this->transport = $this->makeTransport();
        $this->logger->writeLateLines();
    }

    public function isEnabled(): bool
    {
        return $this->options->enabled && ! $this->transport instanceof NullTransport;
    }

    public function transport(): TransportInterface
    {
        return $this->transport;
    }

    public function state(): SendState
    {
        return $this->state;
    }

    public function logger(): SdkLogger
    {
        return $this->logger;
    }

    public function eventFactory(): EventFactory
    {
        return $this->events;
    }

    public function lastEventId(): ?string
    {
        return $this->lastEventId;
    }

    /**
     * Names an active integration in sdk.integrations.
     */
    public function addIntegration(string $name): void
    {
        if (! in_array($name, $this->integrations, true)) {
            $this->integrations[] = $name;
        }
    }

    /**
     * Adds a function that can change or drop each event before before_send.
     *
     * @param  callable(array<mixed>, ?Throwable): (array<mixed>|null)  $processor
     */
    public function addEventProcessor(callable $processor): void
    {
        $this->processors[] = Closure::fromCallable($processor);
    }

    /**
     * Gives the transaction of an event before the SDK builds the event, for
     * the option ignore_transactions. A framework integration needs it when
     * its event processor changes the transaction. The function gets the
     * transaction of the event, or else of the scope.
     *
     * @internal
     *
     * @param  callable(string|null, Throwable|null): (string|null)  $resolver
     */
    public function resolveTransactionUsing(callable $resolver): void
    {
        $this->rules->resolveTransactionUsing(Closure::fromCallable($resolver));
    }

    /**
     * Says if the option ignore_loggers has this name. An integration calls it
     * for a second name of the same logger.
     *
     * @internal
     */
    public function ignoresLogger(string $name): bool
    {
        if (! $this->options->ignoreLoggers->match($name)) {
            return false;
        }
        $this->explainDrop('the option ignore_loggers');

        return true;
    }

    /**
     * With the option debug, writes why one event did not go out. The line
     * has no data of the event.
     *
     * @internal
     */
    public function explainDrop(string $cause): void
    {
        if (! $this->options->debug || $this->explaining) {
            return;
        }
        $this->explaining = true;
        try {
            $this->logger->write('An event did not go out. Cause: ' . $cause . '.');
        } finally {
            $this->explaining = false;
        }
    }

    /**
     * Keeps the real cause when an integration makes a client that is off, for
     * example because its config is not valid.
     *
     * @internal
     */
    public function setOffCause(string $cause): self
    {
        $this->offCause = $cause;

        return $this;
    }

    /**
     * With the option debug, writes why the SDK is off. An integration that
     * makes no event while the SDK is off calls it.
     *
     * @internal
     */
    public function explainOff(): void
    {
        $this->explainDrop($this->offCause);
    }

    /**
     * Names data that an integration adds to the current event. An event
     * processor calls it. When the event is too large, the SDK removes this
     * data before it removes data of the app.
     *
     * @internal
     *
     * @param  non-empty-list<string>  ...$places  The keys to each value, for example ['contexts', 'laravel'].
     */
    public function removeFirst(array ...$places): void
    {
        $this->added[] = array_values($places);
    }

    /**
     * The cause and the end of the current pause, refusal or limit.
     */
    private function waitCause(): ?string
    {
        $wait = $this->state->waitFor('event');

        return $wait === null ? null : sprintf(
            '%s, %s, until %s UTC',
            ['refusal' => 'the server refused the key', 'rate limit' => 'a rate limit'][$wait['kind']] ?? 'an ' . $wait['kind'],
            $wait['cause'],
            gmdate('Y-m-d H:i:s', (int) ceil($wait['until'])),
        );
    }

    public function getScope(): Scope
    {
        return $this->scope;
    }

    /**
     * @param  callable(Scope): void  $callback
     */
    public function configureScope(callable $callback): void
    {
        try {
            $callback($this->getScope());
        } catch (Throwable $error) {
            $this->logger->error('configureScope failed: ' . $error->getMessage());
        }
    }

    /**
     * Runs the callback with a copy of the scope. The changes go away after
     * the callback.
     *
     * @template T
     *
     * @param  callable(Scope): T  $callback
     * @return T
     */
    public function withScope(callable $callback): mixed
    {
        $depth = count($this->scopeStack);
        $this->scopeStack[] = $this->scope;
        $this->scope = clone $this->scope;
        try {
            return $callback($this->scope);
        } finally {
            // After a reset() in the callback, the base scope is the current
            // scope and the stack has no scope of this call.
            if (isset($this->scopeStack[$depth])) {
                $this->scope = $this->scopeStack[$depth];
                array_splice($this->scopeStack, $depth);
            }
        }
    }

    /**
     * Starts a new scope: a copy of the current scope with no breadcrumbs.
     * A queue worker starts one for each job, so the data of one job does
     * not go into the events of the next job.
     */
    public function pushScope(): Scope
    {
        $this->scopeStack[] = $this->scope;
        $this->scope = (clone $this->scope)->clearBreadcrumbs();

        return $this->scope;
    }

    /**
     * Goes back to the scope before the last pushScope().
     */
    public function popScope(): void
    {
        $previous = array_pop($this->scopeStack);
        if ($previous !== null) {
            $this->scope = $previous;
        }
    }

    /**
     * Goes back to the base scope and clears it. A long-running server, for
     * example Octane, calls it at the start of each request (audit P17).
     */
    public function reset(): void
    {
        if ($this->scopeStack !== []) {
            $this->scope = $this->scopeStack[0];
            $this->scopeStack = [];
        }
        $this->scope->clear();
        $this->holds = 0;
    }

    /**
     * Stops the automatic send of the worker mode until releaseAutoFlush(). A
     * queue integration calls it at the start of a job. So a send never uses
     * the time limit of the job. The buffer keeps its limits by count and by
     * bytes: when it is full, it drops new events. flush() still sends.
     * Release the hold in a finally block. With no release, the automatic
     * send stays off.
     *
     * The calls can be nested, for example for a sync job inside a job.
     */
    public function holdAutoFlush(): void
    {
        $this->holds++;
    }

    /**
     * Ends one holdAutoFlush(). It does not send. Call flush() when a wait
     * cannot harm the app, for example after the queue removed the job.
     */
    public function releaseAutoFlush(): void
    {
        $this->holds = max(0, $this->holds - 1);
    }

    /**
     * Captures an exception. The SDK drops a second capture of the same
     * exception object.
     *
     * @param  array{type?: string, handled?: bool, synthetic?: bool, data?: array<string, mixed>}  $mechanism
     * @param  array<string, mixed>  $fields  More event fields, for example logger or extra.
     */
    public function captureException(Throwable $throwable, array $mechanism = [], ?Level $level = null, array $fields = []): ?string
    {
        $outer = Budget::start();
        try {
            if (isset($this->captured[$throwable])) {
                return null;
            }
            if (! $this->options->enabled && ! $this->options->debug) {
                return null;
            }
            $this->captured[$throwable] = true;
            if ($throwable instanceof ErrorException && ($throwable->getSeverity() & ErrorHandler::FATAL_TYPES) !== 0) {
                $this->fatalError = [$throwable->getMessage(), $throwable->getFile(), $throwable->getLine()];
            }
            $level ??= Level::Error;
            if (! $this->accepts($fields + ['level' => $level->value], $throwable, static fn(): array => [$throwable->getMessage()])) {
                return null;
            }
            $mechanism = ['type' => $mechanism['type'] ?? 'generic', 'handled' => $mechanism['handled'] ?? true] + $mechanism;
            $event = $this->events->fromThrowable($throwable, $mechanism, $level);

            return $this->process(array_replace($event, $fields), $throwable);
        } catch (Throwable $error) {
            $this->logger->error('captureException failed: ' . $error->getMessage());

            return null;
        } finally {
            Budget::stop($outer);
        }
    }

    /**
     * Returns true when the SDK already captured this exception object.
     */
    public function wasCaptured(Throwable $throwable): bool
    {
        return isset($this->captured[$throwable]);
    }

    /**
     * Returns true when the error handler of the app captured this PHP error as
     * an ErrorException. The handler can put more text around the message.
     *
     * @internal
     */
    public function wasFatalErrorCaptured(string $message, string $file, int $line): bool
    {
        [$captured, $capturedFile, $capturedLine] = $this->fatalError ?? ['', '', 0];

        return $capturedFile === $file && $capturedLine === $line && str_contains($captured, $message);
    }

    /**
     * Captures a message. A placeholder such as {order} takes its value from
     * $params, and the event keeps the template for the grouping.
     *
     * @param  array<array-key, mixed>  $params
     * @param  array<string, mixed>  $fields  More event fields, for example logger or extra.
     */
    public function captureMessage(string $message, Level|string $level = Level::Info, array $params = [], array $fields = []): ?string
    {
        $outer = Budget::start();
        try {
            $level = is_string($level) ? Level::fromLogLevel($level) : $level;
            $formatted = null;
            $texts = function () use ($message, $params, &$formatted): array {
                return [$message, $formatted = $this->events->formatted($message, $params)];
            };
            if (! $this->accepts($fields + ['level' => $level->value], null, $texts)) {
                return null;
            }

            return $this->process(array_replace($this->events->fromMessage($message, $level, $params, $formatted), $fields), null);
        } catch (Throwable $error) {
            $this->logger->error('captureMessage failed: ' . $error->getMessage());

            return null;
        } finally {
            Budget::stop($outer);
        }
    }

    /**
     * Captures an event in the shape of PROTOCOL.md, section 10. Returns the
     * event id, or null when the SDK dropped the event.
     *
     * @param  array<mixed>  $event
     */
    public function captureEvent(array $event, ?Throwable $hint = null): ?string
    {
        $outer = Budget::start();
        try {
            if (empty($event['message']) && empty($event['exceptions'])) {
                $this->logger->error('captureEvent() got an event with no message and no exceptions, so the SDK dropped it. The server refuses such an event.');

                return null;
            }

            return $this->accepts($event, $hint, static fn(): array => self::textsOf($event)) ? $this->process($event, $hint) : null;
        } catch (Throwable $error) {
            $this->logger->error('captureEvent failed: ' . $error->getMessage());

            return null;
        } finally {
            Budget::stop($outer);
        }
    }

    /**
     * The message of an event and the message of its first exception.
     *
     * @param  array<mixed>  $event
     * @return list<string>
     */
    private static function textsOf(array $event): array
    {
        $message = is_array($event['message'] ?? null) ? $event['message'] : [];
        $exceptions = is_array($event['exceptions'] ?? null) ? $event['exceptions'] : [];
        $exception = is_array($exceptions[0] ?? null) ? $exceptions[0] : [];

        return array_values(array_filter([$message['template'] ?? null, $message['formatted'] ?? null, $exception['message'] ?? null], is_string(...)));
    }

    /**
     * Says if the SDK can send a new event now. The capture methods ask
     * before they build the event. So an event that the SDK must drop costs
     * almost no time, for example in an outage pause.
     *
     * @param  array<mixed>  $fields  The fields that the event has now, for example level and logger.
     * @param  Closure(): list<string>  $texts  The messages of the event, for ignore_messages.
     */
    private function accepts(array $fields, ?Throwable $hint, Closure $texts): bool
    {
        $this->forgetParentProcess();
        if (! $this->isEnabled()) {
            $this->explainDrop($this->offCause);

            return false;
        }
        // before_send, a processor or a log handler can capture again. The
        // SDK drops that event, so the capture does not recurse.
        if (($this->busy && $this->isRunning('process')) || ($this->sending && $this->isRunning('sendBuffer'))) {
            $this->explainDrop('a capture inside before_send, an event processor or a send of the SDK');

            return false;
        }
        $option = $this->rules->ignoredBy($fields, $this->getScope(), $hint, $texts);
        if ($option !== null) {
            $this->explainDrop('the option ' . $option);

            return false;
        }
        if ($this->options->sampleRate < 1.0 && (mt_rand() / mt_getrandmax()) >= $this->options->sampleRate) {
            $this->explainDrop('the option sample_rate');

            return false;
        }
        if (! $this->state->mustDrop('event')) {
            // This send can start a pause.
            $this->sendFullBuffer(1);
        }
        if ($this->state->mustDrop('event')) {
            $this->state->countDropped('event');
            $this->losses->dropped('event');
            if ($this->options->debug) {
                $this->explainDrop($this->waitCause() ?? 'a pause or a limit');
            }

            return false;
        }
        if (! $this->hasRoom(1)) {
            $this->dropForFullBuffer();

            return false;
        }

        return true;
    }

    private function hasRoom(int $bytes): bool
    {
        return ! $this->full && count($this->buffer) < $this->options->maxBufferItems && $this->bufferBytes + $bytes <= $this->options->maxBufferBytes;
    }

    /**
     * Sends a buffer that has no room, when the automatic send is on. So a
     * full buffer never stops the automatic send, for example after the
     * release of a hold.
     */
    private function sendFullBuffer(int $bytes): void
    {
        if ($this->buffer !== [] && ! $this->hasRoom($bytes) && $this->sendsWhileItRuns()) {
            $this->flush();
        }
    }

    private function sendsWhileItRuns(): bool
    {
        return $this->holds === 0 && $this->options->effectiveMode() === 'worker';
    }

    /**
     * @param  array<mixed>  $event
     */
    private function process(array $event, ?Throwable $hint): ?string
    {
        $this->busy = true;
        try {
            $event = $this->prepare($event, $hint);
            if ($event === null) {
                return null;
            }
            $id = Uuid::v4();
            if (! $this->enqueue(['type' => 'event', 'id' => $id, 'data' => $event])) {
                return null;
            }
            $this->lastEventId = $id;

            return $id;
        } catch (Throwable $error) {
            $this->logger->error('captureEvent failed: ' . $error->getMessage());
            $this->explainDrop('an error in the SDK. Another line has the error');

            return null;
        } finally {
            $this->busy = false;
        }
    }

    /**
     * Adds a breadcrumb to the current scope.
     *
     * @param  array<string, mixed>  $data
     */
    public function addBreadcrumb(
        string $message = '',
        string $category = 'default',
        string $type = 'default',
        Level $level = Level::Info,
        array $data = [],
    ): void {
        $outer = Budget::startBreadcrumb();
        try {
            if (! $this->options->enabled || $this->options->maxBreadcrumbs === 0) {
                return;
            }
            // The message comes before the data, so a long message always keeps its start.
            $message = Serializer::cut($message, Breadcrumb::MAX_MESSAGE, $this->textScrubber());
            // The scope keeps a copy, not the live objects (audit P9).
            $copy = [];
            $serialized = $data === [] ? [] : Serializer::value($data, 3, $this->textScrubber());
            foreach (is_array($serialized) ? $serialized : ['value' => $serialized] as $key => $value) {
                $copy[(string) $key] = $value;
            }
            $crumb = Breadcrumb::make($message, $category, $type, $level, $copy, scrubber: $this->textScrubber());
            if ($this->options->beforeBreadcrumb !== null) {
                $crumb = ($this->options->beforeBreadcrumb)($crumb);
                if ($crumb === null) {
                    return;
                }
            }
            $this->getScope()->addBreadcrumb($crumb);
        } catch (Throwable $error) {
            $this->logger->error('addBreadcrumb failed: ' . $error->getMessage());
        } finally {
            Budget::stop($outer);
        }
    }

    /**
     * Sends all buffered items now. Returns one result for each request. It
     * takes 2 seconds at most, and no time during an outage pause.
     *
     * @return list<SendResult>
     */
    public function flush(): array
    {
        $this->forgetParentProcess();
        if ($this->buffer === [] || ($this->sending && $this->isRunning('sendBuffer'))) {
            return [];
        }

        return $this->sendBuffer();
    }

    /**
     * True when the method of this client is in the current call stack.
     *
     * The flags $busy and $sending alone are not sufficient. After an exit()
     * or a fatal error in before_send, PHP runs no finally block, and a Fiber
     * can stop in before_send for ever. Then a flag stays on, and the SDK
     * must still accept events. The stack of a Fiber has the frames of the
     * code that resumed it. The SDK reads the stack only when a flag is on.
     */
    private function isRunning(string $method): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if ($frame['function'] === $method && ($frame['object'] ?? null) === $this) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<SendResult>
     */
    private function sendBuffer(): array
    {
        $items = $this->withoutOldItems();
        $this->emptyBuffer();
        if ($items === []) {
            return [];
        }
        $this->sending = true;
        try {
            $results = $this->transport->send($items, $this->sdk());
            if ($this->options->debug && $this->transport instanceof HttpTransport) {
                $this->explainSend($items, $results);
            }
            if ($results !== [] && $results[count($results) - 1]->ok()) {
                $this->losses->accepted();
            }
            $this->losses->fullBuffer();

            return $results;
        } catch (Throwable $error) {
            $this->logger->error('flush failed: ' . $error->getMessage());

            return [];
        } finally {
            $this->sending = false;
        }
    }

    /**
     * Writes one debug line for each event that the server did not accept.
     *
     * @param  list<array{type: string, id: string, data: array<mixed>}>  $items
     * @param  list<SendResult>  $results
     */
    private function explainSend(array $items, array $results): void
    {
        $causes = [];
        foreach ($results as $result) {
            $causes = array_replace($causes, array_fill_keys($result->ids, $result->ok() ? null : 'the send failed, ' . ($result->code ?? 'status ' . $result->status)));
            foreach ($result->items as $item) {
                if (is_string($item['id'] ?? null) && ($item['status'] ?? null) === 'rejected') {
                    $error = $item['error'] ?? null;
                    $causes[$item['id']] = 'the server rejected it, ' . (is_array($error) && is_string($error['code'] ?? null) ? $error['code'] : 'with no code');
                }
            }
        }
        $wait = $this->waitCause() ?? 'a pause or a limit started before its send';
        foreach ($items as $item) {
            $cause = array_key_exists($item['id'], $causes) ? $causes[$item['id']] : $wait;
            if ($cause !== null) {
                $this->explainDrop($cause);
            }
        }
    }

    /**
     * Another process can start a pause while this process has events in its
     * buffer. These events are old after the pause. If each process sends
     * them, the server gets too many events at the moment that it works again.
     *
     * @return list<array{type: string, id: string, data: array<mixed>}>
     */
    private function withoutOldItems(): array
    {
        $pause = $this->state->lastPauseStart();
        $cause = $this->options->debug ? $this->waitCause() : null;
        $items = [];
        foreach ($this->buffer as $index => $item) {
            if ($this->bufferTimes[$index] < $pause) {
                $this->state->countDropped($item['type']);
                $this->explainDrop($cause ?? 'an outage pause started after its capture');
            } else {
                $items[] = $item;
            }
        }
        if (count($items) < count($this->buffer)) {
            $this->losses->dropped('event');
        }

        return $items;
    }

    /**
     * The process ends. A worker or a command that dropped events writes one
     * line with their number. The shutdown handler calls it.
     *
     * @internal
     */
    public function end(): void
    {
        try {
            $this->forgetParentProcess();
            $this->losses->end();
        } catch (Throwable) {
        }
    }

    private function emptyBuffer(): void
    {
        $this->buffer = [];
        $this->bufferTimes = [];
        $this->bufferBytes = 0;
        $this->full = false;
        $this->bufferSince = null;
    }

    /**
     * After a fork, the child has a copy of the buffer. The parent sends
     * these events, so the child drops its copy.
     */
    private function forgetParentProcess(): void
    {
        $processId = Host::processId();
        if ($processId !== $this->processId) {
            $this->processId = $processId;
            $this->busy = $this->sending = false;
            $this->emptyBuffer();
            $this->losses->forgetParentProcess();
        }
    }

    private function dropForFullBuffer(): void
    {
        $this->explainDrop('the buffer is full, see the options max_buffer_items and max_buffer_bytes');
        $this->state->countFullBuffer('event');
        $this->logger->setup(sprintf(
            'The buffer is full (%d events or %d bytes), so the SDK drops new events until the next send. The options max_buffer_items and max_buffer_bytes change the limits.',
            $this->options->maxBufferItems,
            $this->options->maxBufferBytes,
        ));
    }

    /**
     * Sends a deploy item now, in its own request, and waits for the answer.
     * The buffered events stay in the buffer. It never throws: the result
     * says if the server accepted the deploy, or why not. It ignores the
     * outage pause, because a person waits for the result.
     *
     * Only a server key can send a deploy. The SDK refuses a browser key
     * (mtp_ or rbp_) before it sends a request.
     */
    public function deploy(Deploy $deploy): DeployResult
    {
        try {
            if (! $this->options->enabled) {
                return DeployResult::refused('sdk_disabled', 'The SDK is off (the option enabled is false), so it sent no deploy.');
            }
            $key = $this->options->key;
            if ($key !== null && (str_starts_with($key, 'mtp_') || str_starts_with($key, 'rbp_'))) {
                return DeployResult::refused('browser_key', 'The key is a browser key (mtp_ or rbp_). Only a server key (mts_, or rbs_ for a key from before the rename) can send a deploy. Copy the server key from the Keys page of the project.');
            }
            if ($this->transport instanceof NullTransport) {
                if ($this->options->url === null || $key === null) {
                    return DeployResult::refused('missing_url_or_key', 'The SDK has no URL or no key, so it sent no deploy. Set MOTHTRAP_URL and MOTHTRAP_KEY to the server URL and the server key of the project.');
                }
                $keyProblem = $this->options->keyProblem();
                if ($keyProblem !== null) {
                    return DeployResult::refused('malformed_key', $keyProblem . ' The SDK sent no deploy.');
                }
                $problem = Options::urlProblem($this->options->url);

                return DeployResult::refused('invalid_url', ($problem ?? 'The URL is not valid.') . ' The SDK sent no deploy.');
            }

            $id = Uuid::v4();
            $items = [['type' => 'deploy', 'id' => $id, 'data' => $deploy->toArray()]];
            $results = $this->transport instanceof HttpTransport
                ? $this->transport->sendNow($items, $this->sdk())
                : $this->transport->send($items, $this->sdk());

            return $this->deployResult($id, $results);
        } catch (Throwable $error) {
            $this->logger->error('deploy failed: ' . $error->getMessage());

            return DeployResult::refused('sdk_error', 'The SDK failed to send the deploy: ' . $error->getMessage());
        }
    }

    /**
     * @param  list<SendResult>  $results
     */
    private function deployResult(string $id, array $results): DeployResult
    {
        $result = $results === [] ? null : $results[count($results) - 1];
        if ($result === null) {
            $reason = $this->state->disabledReason(true);
            if ($reason !== null) {
                return DeployResult::refused('turned_off', sprintf('An earlier answer of the server (%s) turned off the SDK for 10 minutes, so it sent no deploy. Correct the cause, then try again.', $reason), $id);
            }
            if ($this->state->isBlocked('deploy', true)) {
                return DeployResult::refused('blocked', 'An earlier answer of the server blocks deploy items for a short time (a rate limit, or a server that does not accept deploys), so the SDK sent no deploy. Try again later.', $id);
            }

            return DeployResult::refused('not_sent', 'The SDK sent no deploy. Read the log of the SDK for the cause.', $id);
        }
        if ($result->status === null) {
            return DeployResult::refused('network_error', 'The deploy did not reach the server: ' . (string) $result->message, $id, $result);
        }

        // The request has one item, so the answer has one item result.
        $item = $result->items[0] ?? null;
        if ($item !== null) {
            if (($item['status'] ?? null) === 'accepted') {
                return new DeployResult(true, 'The server accepted the deploy.' . self::slowWarning($result), null, $id, $result);
            }
            $error = is_array($item['error'] ?? null) ? $item['error'] : [];
            $code = is_string($error['code'] ?? null) ? $error['code'] : 'rejected';
            $message = is_string($error['message'] ?? null) ? $error['message'] : null;

            return DeployResult::refused($code, self::deployItemMessage($code, $message, $result->protocol), $id, $result);
        }

        return DeployResult::refused($result->code ?? (string) $result->status, sprintf(
            'The server refused the deploy with %d%s%s.%s',
            $result->status,
            $result->code !== null ? ' ' . $result->code : '',
            $result->message !== null ? ' (' . rtrim($result->message, '.') . ')' : '',
            self::deployFix($result->code, $result->status),
        ), $id, $result);
    }

    private static function slowWarning(SendResult $result): string
    {
        return $result->seconds <= HttpTransport::SLOW_SECONDS ? '' : sprintf(
            ' Warning: the server is slow, the answer took %.1f seconds. When an event of the app needs more than %d second, the SDK pauses and drops events.',
            $result->seconds,
            HttpTransport::SLOW_SECONDS,
        );
    }

    private static function deployItemMessage(string $code, ?string $message, ?string $protocol): string
    {
        return match ($code) {
            'unsupported_item_type' => 'The server does not accept deploy items. Deploys need Mothtrap server v0.6.0 or later (protocol 1.2).'
                . ($protocol !== null ? ' The server has protocol ' . $protocol . '.' : ''),
            'item_type_not_allowed' => 'The server refused the deploy because the key cannot send deploys. Only a server key can send a deploy.',
            'rate_limited' => 'The server refused the deploy because of a rate limit. Try again later.',
            default => sprintf('The server refused the deploy with %s.%s', $code, $message !== null ? ' ' . $message : ''),
        };
    }

    private static function deployFix(?string $code, int $status): string
    {
        $fix = match ($code) {
            'missing_key', 'malformed_key' => 'Set MOTHTRAP_KEY to the server key of the project. It starts with mts_, or with rbs_ for a key from before the rename.',
            'invalid_key' => 'Copy the current server key from the Keys page of the project.',
            'key_disabled' => 'Turn the key on in the Keys page, or use another key.',
            'rate_limited', 'spool_full', 'too_many_failures', 'busy' => 'Wait for the time in Retry-After, then try again.',
            'unknown_version' => 'The server is older than v0.4.0. Upgrade the server.',
            default => $status === 404 ? 'The server is older than v0.4.0, or MOTHTRAP_URL is wrong.' : null,
        };

        return $fix === null ? '' : ' ' . $fix;
    }

    /**
     * The number of items in the buffer.
     */
    public function pending(): int
    {
        return count($this->buffer);
    }

    /**
     * @return array<string, mixed>
     */
    public function sdk(): array
    {
        $sdk = $this->options->sdk;
        $sdk['integrations'] = array_values(array_unique([...$sdk['integrations'], ...$this->integrations]));
        if ($sdk['integrations'] === []) {
            unset($sdk['integrations']);
        }

        return $sdk;
    }

    /**
     * @param  array<mixed>  $event
     * @return array<mixed>|null
     */
    private function prepare(array $event, ?Throwable $hint): ?array
    {
        $scope = $this->getScope();
        $this->added = [];
        $scrubbed = [];
        if ($this->options->scrub) {
            $scrubbed = $scope->scrubBreadcrumbs($this->scrubBreadcrumb(...));
        }
        $event = $scope->applyTo(self::userAsArray($event));

        if ($this->options->collectRequest && ! isset($event['request']) && ! in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
            $event = $this->addPlainRequest($event);
        }

        foreach ($this->processors as $processor) {
            try {
                $event = $processor($event, $hint);
            } catch (Throwable $error) {
                $this->logger->error('An event processor failed: ' . $error->getMessage());
            }
            if ($event === null) {
                $this->explainDrop('an event processor returned null');

                return null;
            }
        }
        if ($this->rules->ignoresTransaction($event['transaction'] ?? null)) {
            $this->explainDrop('the option ignore_transactions');

            return null;
        }

        if ($this->options->tags !== []) {
            $event['tags'] = (is_array($event['tags'] ?? null) ? $event['tags'] : []) + $this->options->tags;
        }
        $event = $this->readUser($event);
        $event = $this->applyBudget($event);
        if ($this->options->scrub) {
            $event = $this->scrub($event, $scrubbed);
        }

        if ($this->options->beforeSend !== null) {
            try {
                $event = ($this->options->beforeSend)($event, $hint);
            } catch (Throwable $error) {
                // before_send can remove private data. With no result, the SDK
                // must not send the event.
                $this->logger->error('before_send failed, so the SDK dropped the event: ' . $error->getMessage());
                $this->explainDrop('before_send threw an exception');

                return null;
            }
            if ($event === null) {
                $this->explainDrop('before_send returned null');

                return null;
            }
            $event = $this->applyBudget(self::userAsArray($event));
            if (! isset($event['user'])) {
                unset($event['user']);
            } elseif (is_array($event['user']) && isset($event['user']['data'])) {
                $data = Serializer::value($event['user']['data'], 3, $this->userScrubber());
                $event['user']['data'] = is_array($data) ? $data : ['value' => $data];
            }
        }

        return $this->fitSize(self::objectShapes($event));
    }

    /**
     * Makes each field that the schema types as an object encode as a JSON
     * object. PHP encodes an empty array or a list as a JSON array, so the
     * SDK removes an empty object and casts a list to an object.
     *
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    public static function objectShapes(array $event): array
    {
        $event = EventArray::mapKey($event, 'contexts', EventArray::objectsInside(...));
        $event = EventArray::mapKey($event, 'user', static fn(array $user): array => EventArray::objectAt($user, 'data'));
        $event = EventArray::mapKey($event, 'request', static function (array $request): array {
            foreach (['headers', 'cookies', 'env'] as $key) {
                $request = EventArray::objectAt($request, $key);
            }
            if (($request['query'] ?? null) === []) {
                unset($request['query']);
            }

            return $request;
        });
        $event = EventArray::mapEach($event, 'breadcrumbs', static fn(array $crumb): array => EventArray::objectAt($crumb, 'data'));
        $event = EventArray::mapEach($event, 'exceptions', static fn(array $exception): array => EventArray::mapKey($exception, 'mechanism', static fn(array $mechanism): array => EventArray::objectAt($mechanism, 'data')));
        $event = EventArray::mapFrames($event, static fn(array $frame): array => EventArray::objectAt(EventArray::objectAt($frame, 'vars'), 'context'));
        foreach (['extra', 'tags', 'modules', 'trace', 'contexts', 'user', 'request'] as $key) {
            $event = EventArray::objectAt($event, $key);
        }

        return $event;
    }

    /**
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    private function addPlainRequest(array $event): array
    {
        $collector = new RequestCollector($this->options);
        /** @var array<string, mixed> $server */
        $server = $_SERVER;
        $data = Budget::forRequest(static fn(): ?array => $collector->collect($server, $_GET, $_POST, static fn(): string => (string) file_get_contents('php://input')));
        if ($data === null) {
            return $event;
        }
        $event['request'] = $data['request'];
        $event = (new FoundUser(ipAddress: $data['ip']))->addTo($event, $this->options);
        $trace = RequestCollector::trace($data['traceparent']);
        if ($trace !== null && ! isset($event['trace'])) {
            $event['trace'] = $trace;
        }

        return $event;
    }

    /**
     * Makes the user of the event with UserFields (PROTOCOL.md, section 10,
     * "user").
     *
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    private function readUser(array $event): array
    {
        $user = self::userAsArray($event)['user'] ?? null;
        unset($event['user']);
        if (! is_array($user) || $user === []) {
            return $event;
        }
        [$user, $moved] = (new UserFields($this->userScrubber(), $this->options->hidesIpAddress()))->read($user);
        if ($moved !== []) {
            $this->added[] = array_map(static fn(string $name): array => ['user', 'data', $name], $moved);
        }
        if ($user !== []) {
            $event['user'] = $user;
        }

        return $event;
    }

    /**
     * The app can also give an object as the user of an event. It gives only
     * its id.
     *
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    private static function userAsArray(array $event): array
    {
        if (is_object($event['user'] ?? null)) {
            $event['user'] = UserFields::ofObject($event['user']);
        }

        return $event;
    }

    private function userScrubber(): Scrubber
    {
        return $this->userScrubber ??= $this->scrubber->forUser();
    }

    /**
     * The scrubber for the texts that the SDK cuts, or null when the app
     * turned the scrubber off.
     */
    private function textScrubber(): ?Scrubber
    {
        return $this->options->scrub ? $this->scrubber : null;
    }

    /**
     * Cuts each free-form value to the budget of PROTOCOL.md, section 9.
     *
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    private function applyBudget(array $event): array
    {
        $scrubber = $this->textScrubber();
        $cut = static function (array $fields, string $name) use ($scrubber): array {
            if (is_string($fields[$name] ?? null)) {
                $fields[$name] = Serializer::cut($fields[$name], 8192, $scrubber);
            }

            return $fields;
        };
        $event = EventArray::mapKey($event, 'message', static fn(array $message): array => $cut($cut($message, 'formatted'), 'template'));
        $event = EventArray::mapEach($event, 'exceptions', static fn(array $exception): array => $cut($exception, 'message'));
        if (array_key_exists('extra', $event)) {
            $value = Serializer::value($event['extra'], scrubber: $scrubber);
            $event['extra'] = is_array($value) ? $value : ['value' => $value];
        }
        if (is_array($event['contexts'] ?? null)) {
            $contexts = [];
            foreach (array_slice($event['contexts'], 0, Serializer::MAX_KEYS, true) as $name => $context) {
                if (is_array($context)) {
                    $value = Serializer::value($context, Serializer::MAX_DEPTH - 1, $scrubber);
                    $contexts[(string) $name] = is_array($value) ? $value : [];
                }
            }
            $event['contexts'] = $contexts;
        }
        if (is_array($event['tags'] ?? null)) {
            $tags = [];
            foreach (array_slice($event['tags'], 0, 200, true) as $key => $value) {
                $key = (string) $key;
                if (strlen($key) > 64 || $key === '' || ! (is_scalar($value) || $value === null)) {
                    continue;
                }
                $tags[$key] = Serializer::cut(is_bool($value) ? ($value ? 'true' : 'false') : (string) $value, 200, $scrubber);
            }
            $event['tags'] = $tags;
        }
        if (is_array($event['fingerprint'] ?? null)) {
            $fingerprint = [];
            foreach ($event['fingerprint'] as $part) {
                if (is_scalar($part)) {
                    $fingerprint[] = Serializer::cut((string) $part, 200, $scrubber);
                }
            }
            $event['fingerprint'] = $fingerprint;
            if ($fingerprint === []) {
                unset($event['fingerprint']);
            }
        }
        if (is_array($event['breadcrumbs'] ?? null)) {
            $crumbs = [];
            foreach (array_slice(array_values($event['breadcrumbs']), -100) as $crumb) {
                if (is_array($crumb) && isset($crumb['timestamp'])) {
                    if (isset($crumb['data'])) {
                        $data = Serializer::value($crumb['data'], 3, $scrubber);
                        $crumb['data'] = is_array($data) ? $data : ['value' => $data];
                    }
                    $crumbs[] = $cut($crumb, 'message');
                }
            }
            $event['breadcrumbs'] = $crumbs;
        }
        if (is_array($event['request'] ?? null) && array_key_exists('body', $event['request'])) {
            $event['request']['body'] = RequestCollector::cutBody($event['request']['body'], $scrubber);
        }
        foreach (['transaction' => 200, 'logger' => 64, 'environment' => 64, 'release' => 200, 'dist' => 64, 'server_name' => 256] as $field => $max) {
            if (isset($event[$field]) && is_string($event[$field])) {
                $event[$field] = Serializer::cut($event[$field], $max, $scrubber);
            }
        }

        return $event;
    }

    /**
     * @param  array<mixed>  $crumb
     * @return array<string, mixed>
     */
    private function scrubBreadcrumb(array $crumb): array
    {
        if (isset($crumb['data'])) {
            $crumb['data'] = $this->scrubber->scrubCrumb($crumb['data']);
        }
        if (is_string($crumb['message'] ?? null)) {
            $crumb['message'] = $this->scrubber->scrubText($crumb['message']);
        }

        /** @var array<string, mixed> $crumb */
        return $crumb;
    }

    /**
     * @param  array<mixed>  $event
     * @param  array<int, array<string, mixed>>  $scrubbed  The breadcrumbs of the scope that are scrubbed.
     * @return array<mixed>
     */
    private function scrub(array $event, array $scrubbed): array
    {
        $scrubber = $this->scrubber;
        // The rules read a limited number of characters for one event. After it, a
        // text becomes [Truncated]. So the parts that tell most about the error come first.
        Budget::useAll();
        $event = EventArray::mapKey($event, 'message', static function (array $message) use ($scrubber): array {
            foreach (['formatted', 'template'] as $field) {
                if (is_string($message[$field] ?? null)) {
                    $message[$field] = $scrubber->scrubText($message[$field]);
                }
            }
            if (isset($message['params'])) {
                $message['params'] = $scrubber->scrubDeep($message['params']);
            }

            return $message;
        });
        $event = EventArray::mapEach($event, 'exceptions', static function (array $exception) use ($scrubber): array {
            if (is_string($exception['message'] ?? null)) {
                $exception['message'] = $scrubber->scrubText($exception['message']);
            }
            if (is_array($exception['mechanism'] ?? null) && isset($exception['mechanism']['data'])) {
                $exception['mechanism']['data'] = $scrubber->scrubDeep($exception['mechanism']['data']);
            }

            return $exception;
        });

        // The frames of a recursion, of linked exceptions and of the next events
        // have the same source lines.
        if (count($this->scrubbedLines) > self::MAX_SCRUBBED_LINES) {
            $this->scrubbedLines = [];
        }
        $lines = &$this->scrubbedLines;
        $scrubLine = static function (mixed $line) use ($scrubber, &$lines): mixed {
            if (! is_string($line) || isset($lines[$line])) {
                return is_string($line) ? $lines[$line] : $line;
            }
            $clean = $scrubber->scrubLine($line);
            if (! Budget::isOver()) {
                $lines[$line] = $clean;
            }

            return $clean;
        };

        $event = EventArray::mapFrames($event, static function (array $frame) use ($scrubLine): array {
            if (is_array($frame['context'] ?? null)) {
                foreach (['pre', 'post'] as $side) {
                    if (is_array($frame['context'][$side] ?? null)) {
                        $frame['context'][$side] = array_map($scrubLine, $frame['context'][$side]);
                    }
                }
                if (isset($frame['context']['line'])) {
                    $frame['context']['line'] = $scrubLine($frame['context']['line']);
                }
            }

            return $frame;
        });
        // It can be the template of the route.
        $transaction = is_string($event['transaction'] ?? null) ? $event['transaction'] : '';
        if (is_string($event['transaction'] ?? null)) {
            $event['transaction'] = $scrubber->scrubPath($scrubber->scrubText($event['transaction']));
        }
        $event = EventArray::mapKey($event, 'tags', $scrubber->scrubTags(...));
        $event = EventArray::mapKey($event, 'fingerprint', static fn(array $parts): array => array_map(static fn(mixed $part): mixed => is_string($part) ? $scrubber->scrubText($part) : $part, $parts));
        // An event processor can put an object here.
        $contexts = (array) ($event['contexts'] ?? []);
        $extra = (array) ($event['extra'] ?? []);
        [$contexts, $extra] = $scrubber->scrubData($contexts, $extra);
        $event = array_replace($event, array_filter(['contexts' => $contexts, 'extra' => $extra]));
        if (is_array($event['breadcrumbs'] ?? null)) {
            // The breadcrumbs of the scope are at the start of the list. An
            // event processor can change them. Then they need a new scrub. The last
            // breadcrumbs tell most about the error.
            $event['breadcrumbs'] = array_values($event['breadcrumbs']);
            foreach (array_reverse($event['breadcrumbs'], true) as $index => $crumb) {
                $same = isset($scrubbed[$index]) && $crumb === $scrubbed[$index];
                $event['breadcrumbs'][$index] = is_array($crumb) && ! $same ? $this->scrubBreadcrumb($crumb) : $crumb;
            }
        }

        // The arguments of the calls can be large, so they come after the data of the app.
        $event = EventArray::mapFrames($event, static fn(array $frame): array => isset($frame['vars']) ? array_replace($frame, ['vars' => $scrubber->scrubDeep($frame['vars'])]) : $frame);

        // A client writes this data, so it comes last and has its own limits.
        $event = Budget::forRequest(static fn(): array => EventArray::mapKey($event, 'request', static function (array $request) use ($scrubber, $transaction): array {
            $form = false;
            $headers = is_array($request['headers'] ?? null) ? $request['headers'] : [];
            foreach ($headers as $name => $value) {
                if (strtolower((string) $name) === 'content-type' && is_string($value)) {
                    $form = str_starts_with(strtolower(trim($value)), 'application/x-www-form-urlencoded');
                }
            }
            foreach (['query', 'headers', 'env', 'cookies'] as $field) {
                $value = $request[$field] ?? null;
                if ($value === null) {
                    continue;
                }
                $request[$field] = match (true) {
                    $field === 'query' && is_string($value) => $scrubber->scrubQueryString($value),
                    $field === 'headers' && is_array($value) => $scrubber->scrubHeaders($value),
                    $field === 'cookies' && is_array($value) => array_map(static fn(mixed $cookie): mixed => $cookie === '' ? $cookie : Scrubber::FILTERED, $value),
                    default => $scrubber->scrubInput($value),
                };
            }
            if (is_string($request['url'] ?? null)) {
                $request['url'] = $scrubber->scrubUrl($request['url'], $transaction);
            }
            $body = $request['body'] ?? null;
            if ($body !== null) {
                $request['body'] = Budget::forBody(static fn(): mixed => is_string($body) ? $scrubber->scrubBody($body, $form) : $scrubber->scrubInput($body));
            }

            return $request;
        }));

        return $event;
    }

    /**
     * Makes sure that the JSON of the event is 1 MiB or less. It removes the
     * data that the SDK added, and then the least useful data of the app.
     *
     * @param  array<mixed>  $event
     * @return array<mixed>|null
     */
    private function fitSize(array $event): ?array
    {
        /** @var list<Closure(array<mixed>): array<mixed>> $steps */
        $steps = [
            static fn(array $event): array => EventArray::mapFrames($event, static function (array $frame): array {
                unset($frame['vars']);

                return $frame;
            }),
            static fn(array $event): array => EventArray::mapKey($event, 'request', static function (array $request): array {
                if (array_key_exists('body', $request)) {
                    unset($request['body']);
                    $request['body_omitted'] = 'too_large';
                }

                return $request;
            }),
            static fn(array $event): array => EventArray::mapKey($event, 'breadcrumbs', static fn(array $crumbs): array => array_slice($crumbs, -10)),
            static function (array $event): array {
                if (isset($event['extra'])) {
                    $event['extra'] = ['_mothtrap' => 'The SDK removed extra because the event was larger than 1 MiB.'];
                }

                return $event;
            },
            static fn(array $event): array => EventArray::mapFrames($event, static function (array $frame): array {
                unset($frame['context']);

                return $frame;
            }),
        ];
        $bytes = $this->measure($event);
        // First the large groups, and then the small ones if that is not enough.
        foreach ([self::MAX_ADDED_BYTES => self::MAX_ADDED_BYTES, 0 => self::MAX_EVENT_BYTES] as $groupBytes => $enough) {
            foreach ($bytes > $enough ? $this->added : [] as $places) {
                $smaller = self::withoutPlaces($event, $places);
                $left = $this->measure($smaller);
                if ($bytes - $left > $groupBytes) {
                    $event = $smaller;
                    $bytes = $left;
                }
            }
        }
        $this->eventBytes = $bytes;
        if ($bytes <= self::MAX_EVENT_BYTES) {
            return $event;
        }
        foreach ($steps as $step) {
            $event = $step($event);
            if ($this->measure($event) <= self::MAX_EVENT_BYTES) {
                return $event;
            }
        }
        $this->logger->error('The SDK dropped an event that was larger than 1 MiB after it removed optional data.');
        $this->explainDrop('the event is larger than 1 MiB');

        return null;
    }

    /**
     * Puts a note in each place.
     *
     * @param  array<mixed>  $event
     * @param  list<non-empty-list<string>>  $places
     * @return array<mixed>
     */
    private static function withoutPlaces(array $event, array $places): array
    {
        foreach ($places as $place) {
            // A context must be an object.
            $isContext = $place[0] === 'contexts' && count($place) === 2;
            $event = self::replaceAt($event, $place, $isContext ? ['_mothtrap' => self::REMOVED] : self::REMOVED);
        }

        return $event;
    }

    /**
     * Puts the value in the place of the old one, when the place exists.
     *
     * @param  array<mixed>  $data
     * @param  non-empty-list<string>  $place
     * @return array<mixed>
     */
    private static function replaceAt(array $data, array $place, mixed $value): array
    {
        $key = $place[0];
        $inner = array_slice($place, 1);
        if (! array_key_exists($key, $data)) {
            return $data;
        }
        if ($inner === []) {
            $data[$key] = $value;
        } elseif (is_array($data[$key]) || is_object($data[$key])) {
            $changed = self::replaceAt((array) $data[$key], $inner, $value);
            // objectShapes() makes an object of a list.
            $data[$key] = is_array($data[$key]) ? $changed : (object) $changed;
        }

        return $data;
    }

    /**
     * The bytes of the event as JSON. enqueue() needs the same number, and the
     * JSON of an event is a large part of its cost.
     *
     * @param  array<mixed>  $event
     */
    private function measure(array $event): int
    {
        return $this->eventBytes = strlen((string) json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * Puts the item into the buffer. Returns false when the buffer is full.
     *
     * @param  array{type: string, id: string, data: array<mixed>}  $item
     */
    private function enqueue(array $item): bool
    {
        $size = $this->eventBytes;
        $this->sendFullBuffer($size);
        if (! $this->hasRoom($size)) {
            // One large event does not make the buffer full. When the space
            // left is small, the next events do not fit too. Then accepts()
            // refuses them before the SDK builds them.
            $space = $this->options->maxBufferBytes - $this->bufferBytes;
            $this->full = $this->buffer !== [] && $space < 2 * $this->bufferBytes / count($this->buffer);
            $this->dropForFullBuffer();

            return false;
        }
        $this->buffer[] = $item;
        $this->bufferTimes[] = Time::now();
        $this->bufferBytes += $size;
        $this->bufferSince ??= Time::ticks();
        // A send limit above the limit of the buffer has no effect.
        if ($this->sendsWhileItRuns() && (
            count($this->buffer) >= min(self::WORKER_MAX_ITEMS, $this->options->maxBufferItems)
            || $this->bufferBytes >= min(self::WORKER_MAX_BYTES, $this->options->maxBufferBytes)
            || Time::ticks() - $this->bufferSince >= self::WORKER_MAX_SECONDS
        )) {
            $this->flush();
        }

        return true;
    }

    private function makeTransport(): TransportInterface
    {
        if ($this->options->transport !== null) {
            $this->offCause = $this->options->enabled ? 'the option transport is a NullTransport' : $this->offCause;

            return $this->options->transport;
        }
        if (! $this->options->enabled) {
            return new NullTransport();
        }
        $this->offCause = 'the option url or the option key is empty';
        if ($this->options->url === null || $this->options->key === null) {
            $this->logger->setup('The SDK has no URL or no key, so it sends nothing. Set MOTHTRAP_URL and MOTHTRAP_KEY.');

            return new NullTransport();
        }
        $problem = Options::urlProblem($this->options->url);
        if ($problem !== null) {
            $this->offCause = 'the option url is not valid';
            $this->logger->setup($problem . ' The SDK is off.');

            return new NullTransport();
        }
        $problem = $this->options->keyProblem();
        if ($problem !== null) {
            $this->offCause = 'the option key is not valid';
            $this->logger->setup($problem . ' The SDK is off.');

            return new NullTransport();
        }
        // mts_ and mtp_ are the key prefixes. rbs_ and rbp_ are the prefixes of
        // keys from before the rename, and the server still accepts them.
        if (! preg_match('/^(?:mt|rb)[sp]_[0-9a-f]{32}$/', $this->options->key)) {
            $this->logger->setup('The key does not have the form mts_ plus 32 hex characters. The server will refuse it.');
        } elseif (str_starts_with($this->options->key, 'mtp_') || str_starts_with($this->options->key, 'rbp_')) {
            $this->logger->setup('The key is a browser key (mtp_ or rbp_). A PHP app must use the server key (mts_ or rbs_).');
        }

        return new HttpTransport($this->options, $this->state, $this->logger, $this->options->httpClient, $this->losses);
    }
}
