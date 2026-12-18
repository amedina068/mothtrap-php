<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\Client;
use Mothtrap\Options;
use Mothtrap\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

/**
 * The SDK reads MOTHTRAP_* first and the old names RUSTYBAR_* as a
 * fallback. A read of an old name logs one warning.
 */
final class EnvFallbackTest extends TestCase
{
    private const NAMES = ['URL', 'KEY', 'ENVIRONMENT', 'RELEASE'];

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->clearEnv();
    }

    protected function tearDown(): void
    {
        $this->clearEnv();
    }

    private function clearEnv(): void
    {
        foreach (self::NAMES as $name) {
            putenv('MOTHTRAP_' . $name);
            putenv('RUSTYBAR_' . $name);
        }
    }

    private function client(): Client
    {
        return new Client(new Options([
            'project_root' => null,
            'http_client' => new FakeHttpClient(),
            'logger' => function (string $message): void {
                $this->logged[] = $message;
            },
        ]));
    }

    public function test_the_new_names_are_read_with_no_warning(): void
    {
        putenv('MOTHTRAP_URL=https://errors.example.com');
        putenv('MOTHTRAP_KEY=mts_0123456789abcdef0123456789abcdef');
        putenv('MOTHTRAP_ENVIRONMENT=staging');
        putenv('MOTHTRAP_RELEASE=shop@2.4.0');

        $options = $this->client()->options;

        self::assertSame('https://errors.example.com', $options->url);
        self::assertSame('mts_0123456789abcdef0123456789abcdef', $options->key);
        self::assertSame('staging', $options->environment);
        self::assertSame('shop@2.4.0', $options->release);
        self::assertSame([], $options->deprecatedEnv);
        self::assertSame([], $this->logged);
    }

    public function test_the_old_names_are_a_fallback_with_one_warning_each(): void
    {
        putenv('RUSTYBAR_URL=https://errors.example.com');
        putenv('RUSTYBAR_KEY=rbs_0123456789abcdef0123456789abcdef');
        putenv('RUSTYBAR_ENVIRONMENT=staging');
        putenv('RUSTYBAR_RELEASE=shop@2.3.0');

        $options = $this->client()->options;

        self::assertSame('https://errors.example.com', $options->url);
        self::assertSame('rbs_0123456789abcdef0123456789abcdef', $options->key);
        self::assertSame('staging', $options->environment);
        self::assertSame('shop@2.3.0', $options->release);
        self::assertSame(['RUSTYBAR_URL', 'RUSTYBAR_KEY', 'RUSTYBAR_ENVIRONMENT', 'RUSTYBAR_RELEASE'], $options->deprecatedEnv);
        self::assertSame([
            '[mothtrap] RUSTYBAR_URL is deprecated. Rename it to MOTHTRAP_URL.',
            '[mothtrap] RUSTYBAR_KEY is deprecated. Rename it to MOTHTRAP_KEY.',
            '[mothtrap] RUSTYBAR_ENVIRONMENT is deprecated. Rename it to MOTHTRAP_ENVIRONMENT.',
            '[mothtrap] RUSTYBAR_RELEASE is deprecated. Rename it to MOTHTRAP_RELEASE.',
        ], $this->logged);
    }

    public function test_a_new_name_wins_over_an_old_name(): void
    {
        putenv('MOTHTRAP_URL=https://new.example.com');
        putenv('RUSTYBAR_URL=https://old.example.com');
        putenv('MOTHTRAP_KEY=mts_0123456789abcdef0123456789abcdef');

        $options = $this->client()->options;

        self::assertSame('https://new.example.com', $options->url);
        self::assertSame([], $this->logged);
    }

    public function test_an_option_wins_and_the_old_name_is_not_read(): void
    {
        putenv('RUSTYBAR_URL=https://old.example.com');

        $options = new Options(['url' => 'https://errors.example.com', 'release' => null]);

        self::assertSame('https://errors.example.com', $options->url);
        self::assertSame([], $options->deprecatedEnv);
    }
}
