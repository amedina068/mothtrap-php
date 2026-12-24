<?php

declare(strict_types=1);

namespace Mothtrap\Transport;

use Mothtrap\Host;
use Mothtrap\Quiet;
use Mothtrap\Time;
use RuntimeException;

/**
 * Keeps the send state in small files, so that the PHP-FPM workers and the
 * CLI processes of one user on one server share it. PHP has no other store
 * that each server has: APCu is an extra extension, and it does not share
 * its data between PHP-FPM and the CLI.
 *
 * The files are in the folder mothtrap-<user id> of the temporary folder. All
 * the users of the server can write to the temporary folder. Thus the store
 * uses the folder only when it is a real folder (not a symlink), when the
 * user of this process owns it, and when no other user has access to it. In
 * such a folder, no other user can put a symlink or a file. If a check fails,
 * each method throws, and the SDK uses the memory of the process.
 *
 * The files hold JSON. The store never calls unserialize().
 *
 * Another process can remove a file at any moment, so each file function can
 * make a warning. The three public methods keep these warnings away from the
 * error handler of the app.
 */
final class FileStateStore implements AtomicStateStoreInterface
{
    private const MAX_FILE_BYTES = 64 * 1024;

    /** The type bits of a file mode, and the type of a folder. */
    private const TYPE = 0o170000;

    private const FOLDER = 0o040000;

    private readonly string $parent;

    /**
     * @param  string|null  $parent  The folder that gets the folder of the store. The default is the temporary folder of the system.
     */
    public function __construct(?string $parent = null)
    {
        $this->parent = rtrim($parent ?? Host::temporaryFolder(), '/\\');
    }

    public function get(string $key): mixed
    {
        [$value, $until] = Quiet::run(fn(): array => $this->read($this->path($key)));

        return $until < Time::now() ? null : $value;
    }

    public function set(string $key, mixed $value, int $ttlSeconds): void
    {
        Quiet::run(fn() => $this->replace($this->path($key), $value, $ttlSeconds));
    }

    /**
     * Two processes can find the same old value at the same time. The lock
     * makes sure that only one of them replaces it. The store never waits for
     * the lock: when another process has it, that process does the action.
     */
    public function add(string $key, mixed $value, int $ttlSeconds): bool
    {
        return Quiet::run(fn(): bool => $this->addFile($this->path($key), $value, $ttlSeconds));
    }

    private function addFile(string $path, mixed $value, int $ttlSeconds): bool
    {
        if ($this->read($path)[1] >= Time::now()) {
            return false;
        }
        $lock = $this->openLock(dirname($path) . '/lock');
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB) || $this->read($path)[1] >= Time::now()) {
                return false;
            }
            $this->replace($path, $value, $ttlSeconds);

            return true;
        } finally {
            fclose($lock);
        }
    }

    private function replace(string $path, mixed $value, int $ttlSeconds): void
    {
        $temporary = $this->write(dirname($path), $value, $ttlSeconds);
        if (! rename($temporary, $path)) {
            unlink($temporary);
            throw $this->failure('cannot rename a file');
        }
    }

    /**
     * Opens the lock file. fopen() waits with no end for a FIFO, and it can
     * make a file in another folder through a symlink. So the store looks at
     * the name first. Only the user of this process can change the name after
     * that, because the folder is private.
     *
     * @return resource
     */
    private function openLock(string $path)
    {
        clearstatcache(true, $path);
        $isMissing = ! file_exists($path) && ! is_link($path);
        $lock = $isMissing || $this->isRegularFile($path) ? fopen($path, 'c') : false;
        if ($lock === false) {
            throw $this->failure('cannot open the lock');
        }

        return $lock;
    }

    /**
     * False for a symlink, a FIFO, a device and a missing file.
     */
    private function isRegularFile(string $path): bool
    {
        clearstatcache(true, $path);

        return is_file($path) && ! is_link($path);
    }

    private function path(string $key): string
    {
        return $this->directory() . '/' . sha1($key) . '.json';
    }

    /**
     * @return array{0: mixed, 1: float} The value and its end. The end is 0 with no value.
     */
    private function read(string $path): array
    {
        $text = $this->isRegularFile($path) ? file_get_contents($path, false, null, 0, self::MAX_FILE_BYTES) : false;
        $data = $text === false ? null : json_decode($text, true);
        if (! is_array($data) || ! is_numeric($data['until'] ?? null)) {
            return [null, 0.0];
        }

        return [$data['value'] ?? null, (float) $data['until']];
    }

    /**
     * Writes a file with a random name. Returns its path.
     */
    private function write(string $directory, mixed $value, int $ttlSeconds): string
    {
        $this->removeOldFiles($directory);
        $until = Time::now() + $ttlSeconds;
        $text = json_encode(['until' => $until, 'value' => $value], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        [$file, $path] = $this->newFile($directory);
        $written = fwrite($file, $text);
        fclose($file);
        if ($written !== strlen($text)) {
            unlink($path);
            throw $this->failure('cannot write a file');
        }
        // The time of the file is the end of its value, for removeOldFiles().
        touch($path, (int) ceil($until));

        return $path;
    }

    /**
     * Makes an empty file with a random name. The mode x fails when the name
     * exists, also as a symlink.
     *
     * @return array{0: resource, 1: string}
     */
    private function newFile(string $directory): array
    {
        $path = $directory . '/' . bin2hex(random_bytes(16)) . '.tmp';
        $file = fopen($path, 'x');
        if ($file === false) {
            throw $this->failure('cannot make a file');
        }

        return [$file, $path];
    }

    /**
     * A write is rare: the start of a pause, a probe, a refusal or a rate
     * limit. So this is the place to remove the files with an old value.
     */
    private function removeOldFiles(string $directory): void
    {
        $now = Time::now();
        foreach (scandir($directory) ?: [] as $name) {
            $path = $directory . '/' . $name;
            if (preg_match('/\.(json|tmp)$/', $name) === 1 && is_file($path) && (float) filemtime($path) < $now - 60) {
                unlink($path);
            }
        }
    }

    /**
     * Each call does the checks again. A cleaner of the temporary folder can
     * remove the folder, and then another user can make it.
     */
    private function directory(): string
    {
        $user = $this->userId();
        // In a folder that all users can write, only the sticky bit stops
        // another user from the rename of our folder.
        clearstatcache(true, $this->parent);
        $mode = fileperms($this->parent);
        if ($mode === false || ($mode & 0o1002) === 0o0002) {
            throw $this->failure('the folder ' . $this->parent . ' is not safe');
        }
        $directory = $this->parent . '/mothtrap-' . $user;
        clearstatcache(true, $directory);
        if (! file_exists($directory) && ! is_link($directory)) {
            mkdir($directory, 0o700);
            clearstatcache(true, $directory);
        }
        // lstat() reads the link itself, so a symlink is not a folder here.
        $stat = lstat($directory);
        if ($stat === false || ($stat['mode'] & self::TYPE) !== self::FOLDER || $stat['uid'] !== $user || ($stat['mode'] & 0o077) !== 0) {
            throw $this->failure('the folder ' . $directory . ' is not a private folder of this user');
        }

        return $directory;
    }

    /**
     * The user of this process. Without ext-posix, the owner of a new file
     * gives it. Windows has no such owner.
     */
    private function userId(): int
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }
        if (PHP_OS_FAMILY === 'Windows') {
            throw $this->failure('Windows has no file owner');
        }
        $file = tempnam($this->parent, 'mothtrap');
        $owner = $file === false ? false : fileowner($file);
        if ($file !== false) {
            unlink($file);
        }
        if ($owner === false) {
            throw $this->failure('cannot read the user of the process');
        }

        return $owner;
    }

    private function failure(string $cause): RuntimeException
    {
        return new RuntimeException('The state store has a fault: ' . $cause . '.');
    }
}
