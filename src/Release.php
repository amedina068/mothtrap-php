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
     * readable git data. GitInfo reads the git files.
     */
    public static function fromGit(string $projectRoot): ?string
    {
        $sha = GitInfo::commit($projectRoot);

        return $sha === null ? null : substr($sha, 0, self::SHORT_SHA_LENGTH);
    }
}
