<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\CommandLine;
use Mothtrap\Scrubber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CommandLineTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function lines(): iterable
    {
        yield 'a value after "="' => ['artisan sync --password=hunter2 --force', 'artisan sync --password=[Filtered] --force'];
        yield 'a value after a space' => ['artisan sync --token hunter2 --force', 'artisan sync --token [Filtered] --force'];
        yield 'single quotes' => ["artisan sync --token='hunter2 two' --page=2", 'artisan sync --token=[Filtered] --page=2'];
        yield 'double quotes' => ['artisan sync --token "hunter2 \\" two" --page=2', 'artisan sync --token [Filtered] --page=2'];
        yield 'quotes around the option' => ["'php' 'artisan' '--api-key=hunter2 two' '--page=2'", "'php' 'artisan' '--api-key=[Filtered]' '--page=2'"];
        yield 'quotes around the option and around the value' => ["'php' '--password' 'hunter2 two' 'x'", "'php' '--password' [Filtered] 'x'"];
        yield 'a quote in a quoted value' => ["artisan sync --token='hunter2'\\''two' x", 'artisan sync --token=[Filtered] x'];
        yield 'a quote in a quoted option' => ["'--token=hunter2'\"'\"'two' x", "'--token=[Filtered]' x"];
        yield 'an escaped space' => ['artisan sync --token=hunter2\\ two x', 'artisan sync --token=[Filtered] x'];
        yield 'a quote with no end' => ["artisan sync --token='hunter2 two", 'artisan sync --token=[Filtered]'];
        yield 'a quote in the middle' => ['artisan sync --token=hunter2"two three" x', 'artisan sync --token=[Filtered] x'];
        yield 'a command in quotes' => ["The command \"mysql --password=hunter2\" failed.\nExit code: \"1\"", "The command \"mysql --password=[Filtered]\" failed.\nExit code: \"1\""];
        yield 'an option in the value of another option' => ['artisan run --command="x --password=hunter2 y"', 'artisan run --command="x --password=[Filtered] y"'];
        yield 'two values' => ['a --token=hunter2 --secret hunter2 --token hunter2', 'a --token=[Filtered] --secret [Filtered] --token [Filtered]'];
        yield 'the word of the app' => ['artisan sync --iban=hunter2', 'artisan sync --iban=[Filtered]'];
        yield 'an option with no value' => ['artisan sync --token --force', 'artisan sync --token --force'];
        yield 'an option at the end' => ['artisan sync --token', 'artisan sync --token'];
        yield 'no value after "="' => ['artisan sync --token= --force', 'artisan sync --token= --force'];
        yield 'other options' => ['artisan sync --page=2 --name "Ana B" -- x', 'artisan sync --page=2 --name "Ana B" -- x'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sentences(): iterable
    {
        foreach ([
            'The "--token" option requires a value.',
            'The "--password" option does not exist.',
            "The '--token' option is not valid",
            'The --session option is only available here.',
            'Option --token is required',
            'use --password to set it, or --token.',
            'Missing --token. Use --help',
            'Use "--token" or "--key"',
            '--token: the API token',
            'app:sync {--token : The API token} {--password= : The password}',
            "\$this->option('--token') ?? \$default",
            "['--password' => \$password]",
            '-- password hunter',
            'a--token b',
            'one -- two --- three',
        ] as $sentence) {
            yield $sentence => [$sentence];
        }
    }

    #[DataProvider('sentences')]
    public function test_a_text_about_an_option_stays(string $sentence): void
    {
        self::assertSame($sentence, (new Scrubber())->scrubText($sentence));
    }

    #[DataProvider('lines')]
    public function test_it_filters_the_values_of_sensitive_options(string $line, string $expected): void
    {
        self::assertSame($expected, (new CommandLine(new Scrubber(['iban'])))->filter($line));
    }

    /**
     * Symfony Process makes the command line in this way, with quotes around
     * each part.
     */
    public function test_it_reads_the_command_line_of_a_process(): void
    {
        foreach (["it's hunter2", 'hunter2 "x" \\', "hunter2\nnext", '$hunter2 `x`', 'hunter2 --token', 'is hunter2'] as $secret) {
            foreach ([['--password=' . $secret], ['--password', $secret]] as $arguments) {
                $line = implode(' ', array_map(static fn(string $part): string => "'" . str_replace("'", "'\\''", $part) . "'", ['mysqldump', ...$arguments, 'shop']));
                $filtered = (new Scrubber())->scrubText($line);

                self::assertStringContainsString('hunter2', $line);
                self::assertStringNotContainsString('hunter2', $filtered);
                self::assertStringContainsString("'shop'", $filtered);
            }
        }
    }

    public function test_a_very_long_text_takes_little_time(): void
    {
        $line = new CommandLine(new Scrubber());
        foreach (['--', '--token ', '--token=', "'--token' ", "'--token'  '", '--token :', '--token "', "--token '\\''", '--token to', '--token.', '--a', '"--token=\\'] as $part) {
            $text = str_repeat($part, intdiv(200_000, strlen($part)));
            $start = getrusage();
            $line->filter($text);
            $line->filter('--token ' . $text);
            $line->filter("'--token=" . $text);
            $end = getrusage();
            $seconds = $end['ru_utime.tv_sec'] - $start['ru_utime.tv_sec'] + ($end['ru_utime.tv_usec'] - $start['ru_utime.tv_usec']) / 1_000_000;

            self::assertLessThan(1.0, $seconds, 'The text repeats ' . $part);
        }
    }

    public function test_a_text_that_pcre_cannot_read_becomes_a_marker(): void
    {
        $old = [(string) ini_get('pcre.backtrack_limit'), (string) ini_get('pcre.jit')];
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '5');
        try {
            self::assertStringNotContainsString('hunter2', (new CommandLine(new Scrubber()))->filter('artisan sync --password="hunter2 two" --token=\'hunter2\' x'));
        } finally {
            ini_set('pcre.backtrack_limit', $old[0]);
            ini_set('pcre.jit', $old[1]);
        }
    }
}
