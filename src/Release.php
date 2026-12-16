<?php

declare(strict_types=1);

namespace Rustybar;

/**
 * Finds the release of the app: RUSTYBAR_RELEASE, else the commit of
 * .git/HEAD. It reads the git files and runs no shell command.
 */
final class Release
{
    public const SHORT_SHA_LENGTH = 7;

    public static function detect(?string $projectRoot = null): ?string
    {
        $fromEnv = getenv('RUSTYBAR_RELEASE');
        if (is_string($fromEnv) && trim($fromEnv) !== '') {
            return trim($fromEnv);
        }
        if ($projectRoot === null) {
            return null;
        }

        return self::fromGit($projectRoot);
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
        $commonDir = $gitDir;
        $common = @file_get_contents($gitDir . '/commondir');
        if ($common !== false) {
            $commonDir = str_starts_with(trim($common), '/') ? trim($common) : $gitDir . '/' . trim($common);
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
}
