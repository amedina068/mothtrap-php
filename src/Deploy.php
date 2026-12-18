<?php

declare(strict_types=1);

namespace Mothtrap;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * A deploy item of protocol 1.2 (PROTOCOL.md, section 12). It tells the
 * server that a release went to an environment, and which commit it holds.
 *
 * The constructor applies the rules of the schema. A value that breaks a rule
 * gives an InvalidArgumentException, so a bad deploy never leaves the app. An
 * empty optional value is the same as no value.
 */
final class Deploy
{
    public const SHA_PATTERN = '/^[0-9a-f]{7,40}$/';

    public const REPOSITORY_PATTERN = '#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#';

    public readonly string $release;

    public readonly string $environment;

    /** The commit SHA in lowercase. */
    public readonly ?string $commit;

    /** The repository as owner/name. */
    public readonly ?string $repository;

    public readonly ?string $name;

    public readonly ?string $url;

    public readonly ?DateTimeImmutable $startedAt;

    public readonly ?DateTimeImmutable $finishedAt;

    public function __construct(
        string $release,
        string $environment,
        ?string $commit = null,
        ?string $repository = null,
        ?string $name = null,
        ?string $url = null,
        ?DateTimeInterface $startedAt = null,
        ?DateTimeInterface $finishedAt = null,
    ) {
        $this->release = self::text($release, 'release', 200, required: true) ?? '';
        $this->environment = self::text($environment, 'environment', 64, required: true) ?? '';

        $commit = self::blankToNull($commit);
        if ($commit !== null) {
            $commit = strtolower($commit);
            if (preg_match(self::SHA_PATTERN, $commit) !== 1) {
                throw new InvalidArgumentException(sprintf('The commit SHA "%s" is not valid. A commit SHA has 7 to 40 hex characters. Send the full 40 characters.', self::shorten($commit)));
            }
        }
        $this->commit = $commit;

        $repository = self::blankToNull($repository);
        if ($repository !== null) {
            if (strlen($repository) > 200 || preg_match(self::REPOSITORY_PATTERN, $repository) !== 1) {
                throw new InvalidArgumentException(sprintf('The repository "%s" is not valid. Write it as owner/name, for example acme/shop, not as a URL.', self::shorten($repository)));
            }
            if ($commit === null) {
                throw new InvalidArgumentException('The repository needs a commit SHA. Give the commit SHA too, or remove the repository.');
            }
        }
        $this->repository = $repository;

        $this->name = self::text($name, 'name', 200);

        $url = self::blankToNull($url);
        if ($url !== null && (strlen($url) > 2048 || preg_match('#^https?://#i', $url) !== 1)) {
            throw new InvalidArgumentException('The deploy URL is not valid. It must start with http:// or https:// and have 2,048 characters or less.');
        }
        $this->url = $url;

        $this->startedAt = $startedAt === null ? null : DateTimeImmutable::createFromInterface($startedAt);
        $this->finishedAt = $finishedAt === null ? null : DateTimeImmutable::createFromInterface($finishedAt);
    }

    /**
     * The data of the deploy item, in the order of PROTOCOL.md.
     *
     * @return array{release: string, environment: string, started_at?: string, finished_at?: string, commit?: array{sha: string, repository?: string}, name?: string, url?: string}
     */
    public function toArray(): array
    {
        $data = ['release' => $this->release, 'environment' => $this->environment];
        if ($this->startedAt !== null) {
            $data['started_at'] = self::time($this->startedAt);
        }
        if ($this->finishedAt !== null) {
            $data['finished_at'] = self::time($this->finishedAt);
        }
        if ($this->commit !== null) {
            $data['commit'] = ['sha' => $this->commit];
            if ($this->repository !== null) {
                $data['commit']['repository'] = $this->repository;
            }
        }
        if ($this->name !== null) {
            $data['name'] = $this->name;
        }
        if ($this->url !== null) {
            $data['url'] = $this->url;
        }

        return $data;
    }

    private static function time(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    private static function blankToNull(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private static function text(?string $value, string $field, int $max, bool $required = false): ?string
    {
        $value = self::blankToNull($value);
        if ($value === null) {
            if ($required) {
                throw new InvalidArgumentException(sprintf('The deploy has no %s. The %s is necessary.', $field, $field));
            }

            return null;
        }
        $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
        if ($length > $max) {
            throw new InvalidArgumentException(sprintf('The deploy %s has %d characters. The maximum is %d.', $field, $length, $max));
        }

        return $value;
    }

    private static function shorten(string $value): string
    {
        return strlen($value) > 60 ? substr($value, 0, 57) . '...' : $value;
    }
}
