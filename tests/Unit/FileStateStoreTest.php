<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\Tests\Support\BarrierStream;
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
        BarrierStream::stop();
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

    public function test_a_process_does_not_add_while_another_process_has_the_lock(): void
    {
        $store = new FileStateStore($this->parent);
        self::assertTrue($store->add('first', 1, 10));
        $lock = fopen($this->folder . '/lock', 'r+');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));

        self::assertFalse($store->add('key', 1, 10));
        self::assertNull($store->get('key'));
        fclose($lock);
        self::assertTrue($store->add('key', 1, 10));
    }

    public function test_a_process_that_gets_the_lock_too_late_does_not_add(): void
    {
        // The other process adds the key after the first read of this process.
        $other = new FileStateStore($this->parent);
        $folder = BarrierStream::start($this->parent, static fn() => $other->set('key', 'other', 10));

        self::assertFalse((new FileStateStore($folder))->add('key', 'this', 10));
        self::assertSame('other', $other->get('key'));
    }

    public function test_a_process_sees_that_another_process_sent_the_probe(): void
    {
        $clock = TestClock::start();
        $first = new SendState(new FileStateStore($this->parent));
        $second = new SendState(new FileStateStore($this->parent));
        self::assertSame(60.0, $first->startPause());
        $clock->forward(61);
        self::assertTrue($second->startSend());
        self::assertFalse($first->startSend(), 'The probe has no answer yet.');
        $second->answered();

        self::assertTrue($first->startSend());
        self::assertTrue($first->startSend(), 'The pause is over, so no probe is necessary.');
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
        $this->assertNotUsed(new FileStateStore($this->parent));
    }

    /**
     * A cleaner removes the folder while a worker runs, and then another user
     * makes it.
     *
     * @param  callable(string, string): void  $attack
     */
    #[DataProvider('attacks')]
    public function test_a_long_process_does_the_check_again(callable $attack): void
    {
        $store = new FileStateStore($this->parent);
        self::assertTrue($store->add('key', 1, 10));
        self::remove($this->folder);
        $attack($this->parent, $this->folder);
        $this->assertNotUsed($store);
    }

    public function test_a_long_process_makes_the_folder_again(): void
    {
        $store = new FileStateStore($this->parent);
        self::assertTrue($store->add('key', 1, 10));
        self::remove($this->folder);

        self::assertNull($store->get('key'));
        self::assertTrue($store->add('key', 1, 10));
    }

    #[RequiresPhpExtension('pcntl')]
    public function test_a_lock_that_is_not_a_file_never_blocks_the_process(): void
    {
        $store = new FileStateStore($this->parent);
        $store->set('first', 1, 10);
        $target = $this->parent . '/target';
        foreach ([fn() => posix_mkfifo($this->folder . '/lock', 0o600), fn() => symlink($target, $this->folder . '/lock')] as $make) {
            $make();
            // Without the check, the open of a FIFO has no end.
            pcntl_alarm(10);
            try {
                $store->add('key', 1, 10);
                self::fail('The store used a lock that is not a file.');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('cannot open the lock', $error->getMessage());
            } finally {
                pcntl_alarm(0);
            }
            unlink($this->folder . '/lock');
        }
        self::assertFileDoesNotExist($target);
    }

    public function test_a_value_of_the_store_cannot_make_an_endless_pause(): void
    {
        $clock = TestClock::start();
        $store = new FileStateStore($this->parent);
        $store->set('mothtrap.outage', ['until' => $clock->now + 1e9, 'seconds' => 1e9], 1_000_000_000);
        self::assertFalse((new SendState($store))->isPaused());

        $store->set('mothtrap.outage', ['until' => $clock->now + 80_000, 'seconds' => 1e9], 1_000_000_000);
        $clock->forward(SendState::MAX_WAIT_SECONDS);
        self::assertFalse((new SendState($store))->isPaused());
    }

    private function assertNotUsed(FileStateStore $store): void
    {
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
