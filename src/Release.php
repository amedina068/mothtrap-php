<?php

declare(strict_types=1);

namespace Mothtrap;

/**
 * Finds the release of the app: MOTHTRAP_RELEASE, else the old name
 * RUSTYBAR_RELEASE, else the commit of .git/HEAD. It reads the git files
 * and runs no shell command.
 */
final class Release
{
    public const SHORT_SHA_LENGTH = 7;

    public static function detect(?string $projectRoot = null): ?string
    {
        $fromEnv = self::env('MOTHTRAP_RELEASE') ?? self::env('RUSTYBAR_RELEASE');
        if ($fromEnv !== null) {
            return $fromEnv;
        }
        if ($projectRoot === null) {
            return null;
        }

        return self::fromGit($projectRoot);
    }

    /**
     * True when the release comes from the old name RUSTYBAR_RELEASE, because
     * MOTHTRAP_RELEASE is not set.
     */
    public static function usesDeprecatedEnv(): bool
    {
        return self::env('MOTHTRAP_RELEASE') === null && self::env('RUSTYBAR_RELEASE') !== null;
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * Returns the short commit SHA of HEAD, or null when the folder has no
     * readable git data.
     */
    public static function fromGit(string $projectRoot): ?string
    {
        $gitDir = rtrim($projectRoot, '/\\') . '/.git';
        if (is_file($gitDir)) {
            // A worktree or a submodule: ".git" is a file with "gitdir: <path>".
            $pointer = @file_get_contents($gitDir);
            if ($pointer === false || preg_match('/^gitdir:\s*(.+)$/m', $pointer, $match) !== 1) {
                return null;
            }
            $gitDir = str_starts_with($match[1], '/') ? trim($match[1]) : dirname($gitDir) . '/' . trim($match[1]);
            if (! self::isGitDir($gitDir)) {
                return null;
            }
        }
        $head = @file_get_contents($gitDir . '/HEAD');
        if ($head === false) {
            return null;
        }
        $head = trim($head);
        if (preg_match('/^[0-9a-f]{40}$/', $head) === 1) {
            return substr($head, 0, self::SHORT_SHA_LENGTH);
        }
        if (preg_match('/^ref:\s*(\S+)$/', $head, $match) !== 1) {
            return null;
        }
        $ref = $match[1];
        // A ref is a path under the git folder, for example refs/heads/main
        // (audit P13).
        if (preg_match('#^refs/[A-Za-z0-9._/-]+$#', $ref) !== 1 || str_contains($ref, '..')) {
            return null;
        }
        $commonDir = $gitDir;
        $common = @file_get_contents($gitDir . '/commondir');
        if ($common !== false) {
            $commonDir = str_starts_with(trim($common), '/') ? trim($common) : $gitDir . '/' . trim($common);
            if (! self::isGitDir($commonDir)) {
                return null;
            }
        }
        foreach ([$gitDir, $commonDir] as $dir) {
            $sha = @file_get_contents($dir . '/' . $ref);
            if ($sha !== false && preg_match('/^[0-9a-f]{40}/', trim($sha)) === 1) {
                return substr(trim($sha), 0, self::SHORT_SHA_LENGTH);
            }
            $packed = @file_get_contents($dir . '/packed-refs');
            if ($packed !== false && preg_match('/^([0-9a-f]{40}) ' . preg_quote($ref, '/') . '$/m', $packed, $line) === 1) {
                return substr($line[1], 0, self::SHORT_SHA_LENGTH);
            }
        }

        return null;
    }

    /**
     * True when the real path of the folder has a ".git" part, for example
     * /app/.git or /main/.git/worktrees/feature. A worktree and a submodule
     * point into the .git folder of another checkout, so the folder can be
     * outside the project. A gitdir pointer to any other folder is refused
     * (audit P13).
     */
    private static function isGitDir(string $dir): bool
    {
        $real = realpath($dir);

        return $real !== false && is_dir($real) && in_array('.git', explode(DIRECTORY_SEPARATOR, $real), true);
    }
}
