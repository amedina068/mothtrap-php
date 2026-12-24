<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use ErrorException;
use Mothtrap\Event\StacktraceBuilder;
use Mothtrap\Options;
use Mothtrap\Tests\Fixtures\Thrower;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class StacktraceBuilderTest extends TestCase
{
    private function builder(array $options = []): StacktraceBuilder
    {
        return new StacktraceBuilder(new Options($options + ['project_root' => dirname(__DIR__, 2), 'release' => null]));
    }

    private function caught(callable $callback): Throwable
    {
        try {
            $callback();
        } catch (Throwable $error) {
            return $error;
        }
        self::fail('The callback did not throw.');
    }

    public function test_each_frame_has_the_function_that_holds_its_line(): void
    {
        $error = $this->caught(static fn() => (new Thrower())->outer());
        $frames = $this->builder()->fromThrowable($error);

        self::assertSame(Thrower::class . '::inner', $frames[0]['function']);
        self::assertSame(Thrower::THROW_LINE, $frames[0]['line']);
        self::assertSame(Thrower::class . '::outer', $frames[1]['function']);
        self::assertSame(Thrower::CALL_LINE, $frames[1]['line']);
    }

    public function test_the_oldest_frame_has_no_function(): void
    {
        $file = __DIR__ . '/../Fixtures/main-script.php';
        $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file));
        $frames = json_decode((string) $output, true);

        self::assertIsArray($frames);
        $oldest = $frames[array_key_last($frames)];
        self::assertArrayNotHasKey('function', $oldest);
        self::assertSame('fail_here', $frames[0]['function']);
        self::assertSame('call_it', $frames[1]['function']);
    }

    public function test_the_throw_frame_has_its_source_lines(): void
    {
        $error = $this->caught(static fn() => (new Thrower())->outer());
        $frame = $this->builder()->fromThrowable($error)[0];

        self::assertStringContainsString("throw new RuntimeException('thrown by inner')", $frame['context']['line']);
        self::assertCount(5, $frame['context']['pre']);
        self::assertLessThanOrEqual(5, count($frame['context']['post']));
    }

    public function test_context_lines_follow_the_option(): void
    {
        $error = $this->caught(static fn() => (new Thrower())->outer());

        self::assertArrayNotHasKey('context', $this->builder(['context_lines' => 0])->fromThrowable($error)[0]);
        self::assertCount(2, $this->builder(['context_lines' => 2])->fromThrowable($error)[0]['context']['pre']);
    }

    public function test_the_file_is_relative_to_the_project_root(): void
    {
        $error = $this->caught(static fn() => (new Thrower())->outer());
        $frame = $this->builder()->fromThrowable($error)[0];

        self::assertSame('tests/Fixtures/Thrower.php', $frame['file']);
        self::assertSame(realpath(__DIR__ . '/../Fixtures/Thrower.php'), $frame['abs_path']);
    }

    public function test_in_app_is_absent_with_no_rule(): void
    {
        $error = $this->caught(static fn() => (new Thrower())->outer());

        foreach ($this->builder()->fromThrowable($error) as $frame) {
            self::assertArrayNotHasKey('in_app', $frame);
        }
    }

    public function test_in_app_rules_set_the_hint(): void
    {
        $error = $this->caught(static fn() => (new Thrower())->outer());
        $frames = $this->builder(['in_app_include' => ['tests/'], 'in_app_exclude' => ['vendor/']])->fromThrowable($error);

        self::assertTrue($frames[0]['in_app']);
        $vendor = array_values(array_filter($frames, static fn(array $frame): bool => str_contains($frame['abs_path'] ?? '', '/vendor/')));
        self::assertNotEmpty($vendor);
        self::assertFalse($vendor[0]['in_app']);
    }

    public function test_a_closure_name_gets_a_relative_path(): void
    {
        $root = '/srv/app/releases/42';
        $builder = new StacktraceBuilder(new Options(['project_root' => $root, 'release' => null]));
        $frames = $builder->build('/srv/app/releases/42/routes/web.php', 14, [
            ['file' => '/srv/app/releases/42/vendor/x/Pipeline.php', 'line' => 9, 'function' => '{closure:/srv/app/releases/42/routes/web.php:13}'],
            ['file' => '/srv/app/releases/42/public/index.php', 'line' => 3, 'function' => 'Illuminate\\Pipeline\\Pipeline::{closure:Illuminate\\Pipeline\\Pipeline::carry():194}'],
        ]);

        self::assertSame('{closure:routes/web.php:13}', $frames[0]['function']);
        self::assertSame('Illuminate\\Pipeline\\Pipeline::{closure:Illuminate\\Pipeline\\Pipeline::carry():194}', $frames[1]['function']);
        self::assertArrayNotHasKey('function', $frames[2]);
    }

    public function test_a_frame_with_no_file_is_internal(): void
    {
        $frames = $this->builder()->build('/app/a.php', 5, [
            ['function' => '{closure}'],
            ['file' => '/app/a.php', 'line' => 9, 'function' => 'array_map'],
        ]);

        self::assertSame('{closure}', $frames[0]['function']);
        self::assertSame('<internal>', $frames[1]['file']);
        self::assertSame('array_map', $frames[1]['function']);
        self::assertArrayNotHasKey('line', $frames[1]);
    }

    public function test_the_frames_keep_the_newest_200_and_the_oldest_50(): void
    {
        $trace = [];
        for ($i = 0; $i < 400; $i++) {
            $trace[] = ['file' => '/app/f.php', 'line' => $i + 1, 'function' => 'f' . $i];
        }
        $frames = $this->builder()->build('/app/f.php', 1, $trace);

        self::assertCount(250, $frames);
        self::assertSame('f0', $frames[0]['function']);
        self::assertArrayNotHasKey('function', $frames[249]);
    }

    public function test_an_anonymous_class_name_loses_its_memory_address(): void
    {
        $frames = $this->builder()->build('/app/a.php', 1, [['file' => '/app/a.php', 'line' => 2, 'function' => 'handle', 'class' => "class@anonymous\0/app/a.php:3$0"]]);

        self::assertSame('class@anonymous::handle', $frames[0]['function']);
    }

    public function test_frame_vars_are_off_by_default(): void
    {
        $frames = $this->builder()->build('/app/a.php', 1, [['file' => '/app/a.php', 'line' => 2, 'function' => 'f', 'args' => ['secret']]]);
        self::assertArrayNotHasKey('vars', $frames[1]);

        $frames = $this->builder(['include_frame_vars' => true])->build('/app/a.php', 1, [['file' => '/app/a.php', 'line' => 2, 'function' => 'f', 'args' => ['value']]]);
        self::assertSame(['0' => 'value'], $frames[1]['vars']);
    }

    public function test_a_closure_frame_is_named_closure(): void
    {
        $error = $this->caught(Thrower::closure());
        $frames = $this->builder()->fromThrowable($error);

        self::assertStringStartsWith(Thrower::class . '::', $frames[0]['function']);
        self::assertStringContainsString(PHP_VERSION_ID >= 80400 ? '{closure:' : '{closure}', $frames[0]['function']);
        self::assertInstanceOf(RuntimeException::class, $error);
    }

    public function test_a_very_long_stack_reads_no_arguments_of_the_frames_that_it_skips(): void
    {
        // The serializer reads 2,500 values of this argument for each frame.
        $argument = array_fill(0, 100, range(1, 100));
        $recurse = static function (int $depth, array $items) use (&$recurse): void {
            $depth === 0 ? throw new \RuntimeException('deep') : $recurse($depth - 1, $items);
        };
        $builder = $this->builder(['include_frame_vars' => true]);
        $build = function (int $depth) use ($recurse, $argument, $builder): array {
            $error = $this->caught(static fn() => $recurse($depth, $argument));
            $start = getrusage();
            $frames = $builder->fromThrowable($error);
            $end = getrusage();

            return [$frames, ($end['ru_utime.tv_sec'] - $start['ru_utime.tv_sec']) * 1_000_000 + $end['ru_utime.tv_usec'] - $start['ru_utime.tv_usec']];
        };
        $old = (string) ini_set('zend.exception_ignore_args', '0');
        try {
            [, $short] = $build(StacktraceBuilder::MAX_FRAMES);
            [$frames, $long] = $build(5_000);
        } finally {
            ini_set('zend.exception_ignore_args', $old);
        }

        self::assertCount(StacktraceBuilder::MAX_FRAMES, $frames);
        self::assertCount(100, $frames[0]['vars'][1] ?? $frames[1]['vars'][1] ?? []);
        // All the frames of the long stack take 20 times longer.
        self::assertLessThan(5 * $short, $long);
        self::assertSame(__FILE__, (string) realpath(dirname(__DIR__, 2) . '/' . $frames[0]['file']));
        self::assertArrayNotHasKey('function', $frames[StacktraceBuilder::MAX_FRAMES - 1]);
    }

    public function test_an_error_handler_that_throws_is_not_in_the_frames(): void
    {
        // The handler of Laravel: a closure of the framework calls a method that throws.
        $throwing = new class {
            public function handleError(int $level, string $message, string $file, int $line): never
            {
                throw new ErrorException($message, 0, $level, $file, $line);
            }
        };
        set_error_handler(static fn(int $level, string $message, string $file, int $line) => $throwing->handleError($level, $message, $file, $line));
        try {
            $error = $this->caught(fn() => $this->readsUndefinedKey());
        } finally {
            restore_error_handler();
        }

        $frames = $this->builder()->fromThrowable($error);
        self::assertSame(self::class . '::readsUndefinedKey', $frames[0]['function']);
        self::assertStringContainsString("['missing']", $frames[0]['context']['line']);
        self::assertStringNotContainsString('handleError', (string) json_encode(array_column($frames, 'function')));
        self::assertNotSame($frames[0]['line'], $frames[1]['line']);
    }

    private function readsUndefinedKey(): mixed
    {
        return []['missing'];
    }

    public function test_an_error_exception_of_the_app_keeps_its_frames(): void
    {
        $error = $this->caught(fn() => throw new ErrorException('from the app'));
        $other = $this->caught(fn() => throw new ErrorException('another place', 0, E_WARNING, '/srv/other.php', 7));

        self::assertCount(count($error->getTrace()) + 1, $this->builder()->fromThrowable($error));
        self::assertCount(count($other->getTrace()) + 1, $this->builder()->fromThrowable($other));
    }
}
