<?php

declare(strict_types=1);

namespace Mothtrap;

/**
 * Builds a breadcrumb in the shape of PROTOCOL.md, section 10.
 *
 * @phpstan-type BreadcrumbArray array{timestamp: string, type?: string, category?: string, message?: string, level?: string, data?: array<string, mixed>}
 */
final class Breadcrumb
{
    public const MAX_MESSAGE = 8192;

    public const TYPES = ['default', 'http', 'navigation', 'query', 'error', 'user', 'debug'];

    /**
     * @param  array<string, mixed>  $data
     * @return BreadcrumbArray
     */
    public static function make(
        string $message = '',
        string $category = 'default',
        string $type = 'default',
        Level $level = Level::Info,
        array $data = [],
        ?float $timestamp = null,
        ?Scrubber $scrubber = null,
    ): array {
        $crumb = [
            'timestamp' => Time::format($timestamp ?? microtime(true)),
            'type' => in_array($type, self::TYPES, true) ? $type : 'default',
            'category' => substr($category, 0, 64),
            'level' => $level->value,
        ];
        if ($message !== '') {
            $crumb['message'] = Serializer::cut($message, self::MAX_MESSAGE, $scrubber);
        }
        if ($data !== []) {
            $crumb['data'] = $data;
        }

        return $crumb;
    }
}
