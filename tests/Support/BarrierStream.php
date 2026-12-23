<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Support;

use Closure;

/**
 * A stream wrapper over the real files. It calls a function when a process
 * asks for a file lock. So a test can act as another process between the
 * first read and the lock of FileStateStore::add(), each time.
 */
final class BarrierStream
{
    private const SCHEME = 'mothtrap-barrier';

    /** @var (Closure(): void)|null */
    private static ?Closure $beforeLock = null;

    /** @var resource|null */
    public $context;

    /** @var resource|null */
    private $file = null;

    /**
     * Returns the path of the folder in the wrapper.
     *
     * @param  Closure(): void  $beforeLock
     */
    public static function start(string $folder, Closure $beforeLock): string
    {
        self::$beforeLock = $beforeLock;
        stream_wrapper_register(self::SCHEME, self::class);

        return self::SCHEME . '://' . $folder;
    }

    public static function stop(): void
    {
        self::$beforeLock = null;
        if (in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::SCHEME);
        }
    }

    private static function real(string $path): string
    {
        return substr($path, strlen(self::SCHEME . '://'));
    }

    public function stream_open(string $path, string $mode): bool
    {
        $file = @fopen(self::real($path), $mode);
        $this->file = $file === false ? null : $file;

        return $file !== false;
    }

    public function stream_lock(int $operation): bool
    {
        if (($operation & LOCK_EX) !== 0 && self::$beforeLock !== null) {
            (self::$beforeLock)();
        }

        return $this->file !== null && ($operation === 0 || flock($this->file, $operation & 7));
    }

    /**
     * @param  int<1, max>  $count
     */
    public function stream_read(int $count): string|false
    {
        return $this->file === null ? false : fread($this->file, $count);
    }

    public function stream_write(string $data): int
    {
        return $this->file === null ? 0 : (int) fwrite($this->file, $data);
    }

    public function stream_eof(): bool
    {
        return $this->file === null || feof($this->file);
    }

    /**
     * @return array<int|string, int>|false
     */
    public function stream_stat(): array|false
    {
        return $this->file === null ? false : fstat($this->file);
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        return is_array($value) && touch(self::real($path), is_int($value[0] ?? null) ? $value[0] : time());
    }

    /**
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path): array|false
    {
        clearstatcache();

        return @lstat(self::real($path));
    }

    public function rename(string $from, string $to): bool
    {
        return rename(self::real($from), self::real($to));
    }

    public function unlink(string $path): bool
    {
        return unlink(self::real($path));
    }

    public function mkdir(string $path, int $mode): bool
    {
        return mkdir(self::real($path), $mode);
    }
}
