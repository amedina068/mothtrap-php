<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\Tests\Support\TestClock;
use Mothtrap\Time;
use Mothtrap\Transport\FileStateStore;
use Mothtrap\Transport\MemoryStateStore;
use Mothtrap\Transport\SendState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[RequiresPhpExtension('posix')]
final class FileStateStoreTest extends TestCase
{
    private string $parent;

    private string $folder;

    protected function setUp(): void
    {
        $this->parent = sys_get_temp_dir() . '/mothtrap-test-' . bin2hex(random_bytes(8));
        mkdir($this->parent, 0o700);
        $this->folder = $this->parent . '/mothtrap-' . posix_geteuid();
    }

    protected function tearDown(): void
    {
        Time::useClock(null);
        self::remove($this->parent);
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && ! is_link($path)) {
            foreach (array_diff((array) scandir($path), ['.', '..']) as $name) {
                self::remove($path . '/' . $name);
            }
            rmdir($path);

            return;
        }
        unlink($path);
    }

    public function test_two_processes_share_a_value_until_its_end(): void
    {
        $clock = TestClock::start();
        $first = new FileStateStore($this->parent);
        $second = new FileStateStore($this->parent);
        self::assertNull($second->get('key'));

        $first->set('key', ['until' => 1.5], 10);
        self::assertSame(['until' => 1.5], $second->get('key'));
        $clock->forward(11);
        self::assertNull($second->get('key'));
    }

    public function test_only_one_process_can_add_a_key(): void
    {
        $clock = TestClock::start();
        self::assertTrue((new FileStateStore($this->parent))->add('key', 1, 10));
        self::assertFalse((new FileStateStore($this->parent))->add('key', 1, 10));
        $clock->forward(11);
        self::assertTrue((new FileStateStore($this->parent))->add('key', 1, 10));
    }

    public function test_only_the_user_of_the_process_can_read_the_files(): void
    {
        $old = umask(0);
        try {
            (new FileStateStore($this->parent))->set('key', 1, 10);
        } finally {
            umask($old);
        }

        self::assertSame(0o700, fileperms($this->folder) & 0o777);
    }

    /**
     * @return iterable<string, array{callable(string, string): void}>
     */
    public static function attacks(): iterable
    {
        yield 'a symlink to a folder' => [static function (string $parent, string $folder): void {
            mkdir($parent . '/target', 0o700);
            symlink($parent . '/target', $folder);
        }];
        yield 'a symlink to nothing' => [static fn(string $parent, string $folder) => symlink($parent . '/none', $folder)];
        yield 'a folder that other users can write' => [static function (string $parent, string $folder): void {
            mkdir($folder);
            chmod($folder, 0o777);
        }];
        yield 'a file' => [static fn(string $parent, string $folder) => touch($folder)];
        yield 'a parent with no sticky bit' => [static fn(string $parent, string $folder) => chmod($parent, 0o777)];
    }

    /**
     * @param  callable(string, string): void  $attack
     */
    #[DataProvider('attacks')]
    public function test_a_folder_that_is_not_safe_is_not_used(callable $attack): void
    {
        $attack($this->parent, $this->folder);
        $store = new FileStateStore($this->parent);
        foreach ([fn() => $store->get('key'), fn() => $store->set('key', 1, 10), fn() => $store->add('key', 1, 10)] as $call) {
            try {
                $call();
                self::fail('The store used a folder that is not safe.');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('The state store has a fault', $error->getMessage());
            }
        }
        self::assertSame([], glob($this->parent . '/target/*'));

        // The pause still works, in the memory of the process.
        $state = new SendState($store);
        self::assertSame(60.0, $state->startPause());
        self::assertTrue($state->isPaused());
    }

    public function test_a_broken_file_is_the_same_as_no_value(): void
    {
        $store = new FileStateStore($this->parent);
        $store->set('key', 1, 10);
        foreach (glob($this->folder . '/*.json') ?: [] as $file) {
            file_put_contents($file, 'O:8:"stdClass":0:{}');
        }

        self::assertNull($store->get('key'));
        self::assertTrue($store->add('key', 2, 10));
    }

    public function test_the_old_files_go_away(): void
    {
        $clock = TestClock::start();
        $clock->now = (float) time();
        $store = new FileStateStore($this->parent);
        $store->set('old', 1, 10);
        $clock->forward(100);
        $store->set('new', 1, 10);

        self::assertCount(1, glob($this->folder . '/*.json') ?: []);
    }

    public function test_many_processes_send_one_probe(): void
    {
        // The process of an earlier probe ended with no result. Its claim is old.
        $script = dirname(__DIR__) . '/Fixtures/probe-process.php';
        $state = new SendState(new FileStateStore($this->parent), '', 1.0);
        $state->startPause();
        usleep(1_100_000);
        $claims = glob($this->folder . '/*.json') ?: [];
        self::assertTrue($state->startSend());
        foreach (array_diff(glob($this->folder . '/*.json') ?: [], $claims) as $claim) {
            file_put_contents($claim, '{"until":1,"value":1}');
        }

        $processes = [];
        for ($i = 0; $i < 8; $i++) {
            $process = proc_open([PHP_BINARY, $script, $this->parent], [1 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $processes[] = [$process, $pipes[1]];
        }
        $answers = [];
        foreach ($processes as [$process, $pipe]) {
            $answers[] = stream_get_contents($pipe);
            proc_close($process);
        }
        sort($answers);

        self::assertSame(['dropped', 'dropped', 'dropped', 'dropped', 'dropped', 'dropped', 'dropped', 'probe'], $answers);
    }

    public function test_the_memory_store_has_the_same_rules(): void
    {
        $clock = TestClock::start();
        $store = new MemoryStateStore();
        self::assertTrue($store->add('key', 1, 10));
        self::assertFalse($store->add('key', 2, 10));
        self::assertSame(1, $store->get('key'));
        $clock->forward(11);
        self::assertTrue($store->add('key', 2, 10));
    }
}
