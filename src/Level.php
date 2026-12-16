<?php

declare(strict_types=1);

namespace Rustybar;

/**
 * The levels of protocol v1 (PROTOCOL.md, section 10).
 */
enum Level: string
{
    case Debug = 'debug';
    case Info = 'info';
    case Warning = 'warning';
    case Error = 'error';
    case Critical = 'critical';
    case Fatal = 'fatal';

    /**
     * Maps a PSR-3 or Monolog level name to a protocol level.
     */
    public static function fromLogLevel(string $level): self
    {
        return match (strtolower($level)) {
            'debug' => self::Debug,
            'info', 'notice' => self::Info,
            'warning', 'warn' => self::Warning,
            'error' => self::Error,
            'critical' => self::Critical,
            'alert', 'emergency', 'fatal' => self::Fatal,
            default => self::Error,
        };
    }

    /**
     * The rank of the level, from 0 (debug) to 5 (fatal).
     */
    public function rank(): int
    {
        return match ($this) {
            self::Debug => 0,
            self::Info => 1,
            self::Warning => 2,
            self::Error => 3,
            self::Critical => 4,
            self::Fatal => 5,
        };
    }
}
