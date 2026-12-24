<?php

declare(strict_types=1);

namespace Mothtrap;

use Closure;
use Throwable;

/**
 * The options that decide if the app reports an event: min_level and the
 * ignore options. The client asks before it builds the event, so an ignored
 * event costs almost no time.
 *
 * @internal
 */
final class ReportRules
{
    /** @var (Closure(string|null, Throwable|null): (string|null))|null */
    private ?Closure $transaction = null;

    private readonly bool $isEmpty;

    public function __construct(private readonly Options $options)
    {
        $this->isEmpty = $options->minLevel === null && $options->ignoreExceptions === []
            && $options->ignoreMessages->isEmpty() && $options->ignoreTransactions->isEmpty() && $options->ignoreLoggers->isEmpty();
    }

    /**
     * @param  Closure(string|null, Throwable|null): (string|null)  $resolver
     */
    public function resolveTransactionUsing(Closure $resolver): void
    {
        $this->transaction = $resolver;
    }

    /**
     * Returns the option that ignores the event, or null when the event can
     * go out.
     *
     * @param  array<mixed>  $fields  The fields that the event has: level, logger and transaction.
     * @param  Closure(): list<string>  $texts  The messages of the event.
     */
    public function ignoredBy(array $fields, Scope $scope, ?Throwable $hint, Closure $texts): ?string
    {
        if ($this->isEmpty) {
            return null;
        }
        $level = $scope->getLevel() ?? Level::fromLogLevel(is_string($fields['level'] ?? null) ? $fields['level'] : 'error');
        if ($this->options->minLevel !== null && $level->rank() < $this->options->minLevel->rank()) {
            return 'min_level';
        }
        foreach ($hint === null ? [] : $this->options->ignoreExceptions as $class) {
            if ($hint instanceof $class) {
                return 'ignore_exceptions';
            }
        }
        if (is_string($fields['logger'] ?? null) && $this->options->ignoreLoggers->match($fields['logger'])) {
            return 'ignore_loggers';
        }
        if (! $this->options->ignoreTransactions->isEmpty()
            && $this->ignoresTransaction($this->transactionOf($fields['transaction'] ?? $scope->getTransaction(), $hint))) {
            return 'ignore_transactions';
        }
        foreach ($this->options->ignoreMessages->isEmpty() ? [] : $texts() as $text) {
            if ($this->options->ignoreMessages->match($text)) {
                return 'ignore_messages';
            }
        }

        return null;
    }

    public function ignoresTransaction(mixed $transaction): bool
    {
        return is_string($transaction) && $this->options->ignoreTransactions->match($transaction);
    }

    private function transactionOf(mixed $current, ?Throwable $hint): ?string
    {
        $current = is_string($current) ? $current : null;
        try {
            return $this->transaction === null ? $current : ($this->transaction)($current, $hint);
        } catch (Throwable) {
            return $current;
        }
    }
}
