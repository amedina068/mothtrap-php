<?php

declare(strict_types=1);

namespace Mothtrap;

/**
 * Reads the commit and the repository of a checkout from the git files. It
 * runs no shell command, so it works where the git binary is missing. It has
 * no framework code, so each PHP framework can use it.
 */
final class GitInfo
{
    /**
     * The commit SHA of the deploy: MOTHTRAP_COMMIT, else the commit of HEAD.
     */
    public static function detectCommit(?string $projectRoot): ?string
    {
        $fromEnv = self::env('MOTHTRAP_COMMIT');
        if ($fromEnv !== null) {
            return $fromEnv;
        }

        return $projectRoot === null ? null : self::commit($projectRoot);
    }

    /**
     * The repository of the deploy as owner/name: MOTHTRAP_REPOSITORY, else
     * the URL of the remote origin.
     */
    public static function detectRepository(?string $projectRoot): ?string
    {
        $fromEnv = self::env('MOTHTRAP_REPOSITORY');
        if ($fromEnv !== null) {
            return $fromEnv;
        }

        return $projectRoot === null ? null : self::repository($projectRoot);
    }

    /**
     * Returns the full SHA of HEAD (40 lowercase hex characters), or null when
     * the folder has no readable git data. A branch ref comes from its loose
     * file, else from packed-refs.
     */
    public static function commit(string $projectRoot): ?string
    {
        return Host::ask(static fn(): ?string => Quiet::run(static fn(): ?string => self::readCommit($projectRoot)));
    }

    private static function readCommit(string $projectRoot): ?string
    {
        $dirs = self::gitDirs($projectRoot);
        if ($dirs === null) {
            return null;
        }
        [$gitDir, $commonDir] = $dirs;
        $head = file_get_contents($gitDir . '/HEAD');
        if ($head === false) {
            return null;
        }
        $head = trim($head);
        if (preg_match('/^[0-9a-f]{40}$/', $head) === 1) {
            return $head;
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
        foreach (array_unique([$gitDir, $commonDir]) as $dir) {
            $sha = file_get_contents($dir . '/' . $ref);
            if ($sha !== false && preg_match('/^([0-9a-f]{40})/', trim($sha), $loose) === 1) {
                return $loose[1];
            }
            $packed = file_get_contents($dir . '/packed-refs');
            if ($packed !== false && preg_match('/^([0-9a-f]{40}) ' . preg_quote($ref, '/') . '$/m', $packed, $line) === 1) {
                return $line[1];
            }
        }

        return null;
    }

    /**
     * Returns the repository of the remote origin as owner/name, or null when
     * the checkout has no origin or the URL has another form.
     */
    public static function repository(string $projectRoot): ?string
    {
        return Host::ask(static fn(): ?string => Quiet::run(static fn(): ?string => self::readRepository($projectRoot)));
    }

    private static function readRepository(string $projectRoot): ?string
    {
        $dirs = self::gitDirs($projectRoot);
        if ($dirs === null) {
            return null;
        }
        $config = file_get_contents($dirs[1] . '/config');
        if ($config === false) {
            return null;
        }
        $inOrigin = false;
        foreach (preg_split('/\R/', $config) ?: [] as $line) {
            $line = trim($line);
            if (str_starts_with($line, '[')) {
                $inOrigin = preg_match('/^\[remote\s+"origin"\]$/', $line) === 1;

                continue;
            }
            if ($inOrigin && preg_match('/^url\s*=\s*(.+)$/', $line, $match) === 1) {
                return self::repositoryFromUrl(trim($match[1], " \t\""));
            }
        }

        return null;
    }

    /**
     * Turns a remote URL into owner/name. It reads the SSH form
     * (git@github.com:acme/shop.git) and the URL forms (https://, ssh://,
     * git://). A URL with more than two path parts, for example a GitLab
     * subgroup, gives null.
     */
    public static function repositoryFromUrl(string $url): ?string
    {
        $url = trim($url);
        if (preg_match('#^(?:https?|ssh|git)://[^/]+/(.+)$#i', $url, $match) === 1) {
            $path = $match[1];
        } elseif (preg_match('#^[A-Za-z0-9._-]+@[^:/]+:(?!/)(.+)$#', $url, $match) === 1) {
            $path = $match[1];
        } else {
            return null;
        }
        $path = (string) preg_replace('#\.git$#', '', trim($path, '/'));
        if (strlen($path) > 200 || preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $path) !== 1) {
            return null;
        }

        return $path;
    }

    /**
     * Returns the git folder and the common git folder of a checkout. In a
     * worktree, the common folder has the refs and the config.
     *
     * @return array{string, string}|null
     */
    private static function gitDirs(string $projectRoot): ?array
    {
        $gitDir = rtrim($projectRoot, '/\\') . '/.git';
        if (is_file($gitDir)) {
            // A worktree or a submodule: ".git" is a file with "gitdir: <path>".
            $pointer = file_get_contents($gitDir);
            if ($pointer === false || preg_match('/^gitdir:\s*(.+)$/m', $pointer, $match) !== 1) {
                return null;
            }
            $gitDir = str_starts_with($match[1], '/') ? trim($match[1]) : dirname($gitDir) . '/' . trim($match[1]);
            if (! self::isGitDir($gitDir)) {
                return null;
            }
        } elseif (! is_dir($gitDir)) {
            return null;
        }
        $commonDir = $gitDir;
        $common = file_get_contents($gitDir . '/commondir');
        if ($common !== false) {
            $commonDir = str_starts_with(trim($common), '/') ? trim($common) : $gitDir . '/' . trim($common);
            if (! self::isGitDir($commonDir)) {
                return null;
            }
        }

        return [$gitDir, $commonDir];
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

    private static function env(string $name): ?string
    {
        $value = trim((string) Host::env($name));

        return $value === '' ? null : $value;
    }
}
