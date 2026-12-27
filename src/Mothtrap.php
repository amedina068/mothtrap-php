<?php

declare(strict_types=1);

namespace Mothtrap;

use Mothtrap\Transport\SendResult;
use Throwable;

/**
 * The global entry point of the SDK.
 *
 *     Mothtrap\Mothtrap::init(['url' => 'https://errors.example.com', 'key' => 'mts_...']);
 *     Mothtrap\Mothtrap::captureException($exception);
 *
 * Each method does nothing before init() and never throws.
 */
final class Mothtrap
{
    private static ?Client $client = null;

    /**
     * Makes the global client. It registers the error handlers and the send
     * at shutdown, unless the options turn them off.
     *
     * @param  array<string, mixed>  $options
     */
    public static function init(#[\SensitiveParameter] array $options = []): Client
    {
        try {
            $client = new Client(new Options($options));
        } catch (Throwable $error) {
            $logger = SdkLogger::withoutClient(is_callable($options['logger'] ?? null) ? $options['logger'] : null);
            $logger->error('init failed, so the SDK is off: ' . $error->getMessage());
            // Each value that the options read from the host has a value here.
            $client = new Client(new Options(['enabled' => false, 'url' => null, 'key' => null, 'environment' => null, 'release' => null]));
        }
        self::$client = $client;
        if ($client->options->enabled) {
            try {
                if ($client->options->registerErrorHandlers) {
                    ErrorHandler::register($client);
                } else {
                    ErrorHandler::registerFlush($client);
                }
            } catch (Throwable $error) {
                $client->logger()->error('The SDK could not register its PHP handlers: ' . $error->getMessage());
            }
        }

        return $client;
    }

    /**
     * Uses a client that the app made itself, for example in a container.
     */
    public static function setClient(?Client $client): void
    {
        self::$client = $client;
    }

    public static function getClient(): ?Client
    {
        return self::$client;
    }

    /**
     * @param  array{type?: string, handled?: bool, synthetic?: bool, data?: array<string, mixed>}  $mechanism
     */
    public static function captureException(Throwable $throwable, array $mechanism = []): ?string
    {
        return self::$client?->captureException($throwable, $mechanism);
    }

    /**
     * @param  array<array-key, mixed>  $params
     */
    public static function captureMessage(string $message, Level|string $level = Level::Info, array $params = []): ?string
    {
        return self::$client?->captureMessage($message, $level, $params);
    }

    /**
     * @param  array<string, mixed>  $event
     */
    public static function captureEvent(array $event): ?string
    {
        return self::$client?->captureEvent($event);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function addBreadcrumb(
        string $message = '',
        string $category = 'default',
        string $type = 'default',
        Level $level = Level::Info,
        array $data = [],
    ): void {
        self::$client?->addBreadcrumb($message, $category, $type, $level, $data);
    }

    /**
     * @param  callable(Scope): void  $callback
     */
    public static function configureScope(callable $callback): void
    {
        self::$client?->configureScope($callback);
    }

    /**
     * @param  callable(Scope): mixed  $callback
     */
    public static function withScope(callable $callback): mixed
    {
        if (self::$client === null) {
            return $callback(new Scope());
        }

        return self::$client->withScope($callback);
    }

    /**
     * Sets the user of the next events. See Scope::setUser().
     *
     * @param  array<string, mixed>|object|null  $user  An object gives only its id. null removes the user.
     */
    public static function setUser(array|object|null $user): void
    {
        self::$client?->getScope()->setUser($user);
    }

    public static function setTag(string $key, string|int|float|bool $value): void
    {
        self::$client?->getScope()->setTag($key, $value);
    }

    /**
     * @param  array<string, mixed>|null  $context
     */
    public static function setContext(string $name, ?array $context): void
    {
        self::$client?->getScope()->setContext($name, $context);
    }

    public static function setExtra(string $key, mixed $value): void
    {
        self::$client?->getScope()->setExtra($key, $value);
    }

    /**
     * Sends the buffered events now.
     *
     * @return list<SendResult>
     */
    public static function flush(): array
    {
        return self::$client?->flush() ?? [];
    }

    /**
     * Sends a deploy item now and waits for the answer.
     */
    public static function deploy(Deploy $deploy): DeployResult
    {
        return self::$client?->deploy($deploy)
            ?? DeployResult::refused('no_client', 'The SDK has no client. Call Mothtrap::init() first.');
    }

    public static function lastEventId(): ?string
    {
        return self::$client?->lastEventId();
    }
}
