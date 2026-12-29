<?php

declare(strict_types=1);

namespace Mothtrap\Event;

use Mothtrap\Host;
use Mothtrap\Quiet;
use Mothtrap\Scrubber;
use Mothtrap\Serializer;

/**
 * Reads the source lines around a frame line from disk.
 */
final class SourceReader
{
    private const MAX_FILE_BYTES = 2 * 1024 * 1024;

    private const MAX_CACHED_FILES = 50;

    /** The cache keeps this much of a long line. The rules read more than the cut keeps. */
    private const MAX_KEPT = 4096;

    /** @var array<string, list<string>|null> */
    private array $cache = [];

    public function __construct(private readonly ?Scrubber $scrubber = null) {}

    /**
     * @return array{pre?: list<string>, line?: string, post?: list<string>}|null
     */
    public function context(string $path, int $line, int $lines): ?array
    {
        if ($lines <= 0 || $line < 1) {
            return null;
        }
        $source = $this->lines($path);
        if ($source === null || ! isset($source[$line - 1])) {
            return null;
        }
        $index = $line - 1;
        $start = max(0, $index - $lines);
        $context = [
            'pre' => array_map($this->cut(...), array_slice($source, $start, $index - $start)),
            'line' => $this->cut($source[$index]),
            'post' => array_map($this->cut(...), array_slice($source, $index + 1, $lines)),
        ];
        if ($context['pre'] === []) {
            unset($context['pre']);
        }
        if ($context['post'] === []) {
            unset($context['post']);
        }

        return $context;
    }

    /**
     * @return list<string>|null
     */
    private function lines(string $path): ?array
    {
        if (array_key_exists($path, $this->cache)) {
            return $this->cache[$path];
        }
        if (count($this->cache) >= self::MAX_CACHED_FILES) {
            array_shift($this->cache);
        }
        $content = Host::ask(static fn(): string|false => Quiet::run(static function () use ($path): string|false {
            if (! is_file($path) || ! is_readable($path)) {
                return false;
            }
            $size = filesize($path);

            return $size !== false && $size <= self::MAX_FILE_BYTES ? file_get_contents($path) : false;
        }), false);

        return $this->cache[$path] = $content === false ? null : array_map(
            static fn(string $text): string => Serializer::start(rtrim($text, "\r"), self::MAX_KEPT),
            explode("\n", $content),
        );
    }

    /** Only the lines of a frame go through the rules, not each line of the file. */
    private function cut(string $line): string
    {
        return Serializer::cut($line, 1024, $this->scrubber);
    }
}
