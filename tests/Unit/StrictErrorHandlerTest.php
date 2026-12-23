<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Closure;
use ErrorException;
use Mothtrap\Client;
use Mothtrap\Event\SourceReader;
use Mothtrap\GitInfo;
use Mothtrap\Http\NetworkException;
use Mothtrap\Http\StreamClient;
use Mothtrap\Options;
use Mothtrap\Tests\Support\FakeHttpClient;
use Mothtrap\Tests\Support\TestClock;
use Mothtrap\Time;
use Mothtrap\Transport\FileStateStore;
use Mothtrap\Transport\SendState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * An app can turn each warning into an exception, or log it, and its handler
 * often does not look at the operator "@". No warning of the SDK reaches such
 * a handler, and the pause works.
 */
#[RequiresPhpExtension('posix')]
final class StrictErrorHandlerTest extends TestCase
{
    private string $folder;

    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/mothtrap-test-' . bin2hex(random_bytes(8));
        mkdir($this->folder, 0o700);
    }

    protected function tearDown(): void
    {
        Time::useClock(null);
        self::remove($this->folder);
    }

    private static function remove(string $path): void
    {
        foreach (array_diff((array) scandir($path), ['.', '..']) as $name) {
            is_dir($path . '/' . $name) ? self::remove($path . '/' . $name) : unlink($path . '/' . $name);
        }
        rmdir($path);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     */
    private function strictly(Closure $call): mixed
    {
        set_error_handler(function (int $type, string $message, string $file, int $line): never {
            $this->warnings[] = $message;
            throw new ErrorException($message, 0, $type, $file, $line);
        });
        try {
            return $call();
        } finally {
            restore_error_handler();
            self::assertSame([], $this->warnings);
        }
    }

    private function client(FakeHttpClient $http): Client
    {
        return new Client(new Options([
            'url' => 'https://errors.example.com',
            'key' => 'mts_0123456789abcdef0123456789abcdef',
            'project_root' => $this->folder,
            'http_client' => $http,
            'state_store' => new FileStateStore($this->folder),
            'logger' => static function (): void {},
        ]));
    }

    public function test_a_healthy_process_makes_no_warning(): void
    {
        $http = new FakeHttpClient();
        $this->strictly(function () use ($http): void {
            for ($process = 0; $process < 2; $process++) {
                $client = $this->client($http);
                $client->addBreadcrumb('a step');
                $client->captureMessage('x');
                $client->flush();
                $client->end();
            }
        });

        self::assertCount(2, $http->requests);
    }

    public function test_the_processes_share_the_pause_and_the_recovery(): void
    {
        $clock = TestClock::start();
        $http = (new FakeHttpClient())->queue(new NetworkException('down'));
        $send = fn() => $this->strictly(function () use ($http): void {
            $client = $this->client($http);
            $client->captureMessage('x');
            $client->flush();
            $client->end();
        });
        $send();
        $send();
        $send();
        self::assertCount(1, $http->requests);

        $clock->forward(61);
        $send();
        $send();
        self::assertCount(3, $http->requests);
    }

    public function test_the_store_makes_no_warning_when_it_cannot_work(): void
    {
        mkdir($this->folder . '/mothtrap-' . posix_geteuid() . '/lock', 0o700, true);
        $this->strictly(function (): void {
            $state = new SendState(new FileStateStore($this->folder), pauseSeconds: 60.0);
            self::assertTrue($state->once('name', 10));
            $state->startPause();
            self::assertTrue($state->isPaused());
            self::assertFalse((new SendState(new FileStateStore($this->folder . '/missing')))->remember('name', 1, 10));
        });
    }

    public function test_the_git_files_and_the_source_files_make_no_warning(): void
    {
        $this->strictly(function (): void {
            self::assertNull(GitInfo::commit($this->folder));
            mkdir($this->folder . '/.git');
            self::assertNull(GitInfo::commit($this->folder));
            self::assertNull(GitInfo::repository($this->folder));
            file_put_contents($this->folder . '/.git/HEAD', 'ref: refs/heads/main');
            self::assertNull(GitInfo::commit($this->folder));
            self::assertNull((new SourceReader())->context($this->folder . '/missing.php', 3, 2));
        });
    }

    public function test_a_connection_that_fails_makes_no_warning_and_keeps_its_cause(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $address = (string) stream_socket_get_name($server, false);
        $errors = $this->strictly(static function () use ($address, $server): array {
            $errors = [];
            // The server speaks no TLS, and then the port is closed.
            $process = proc_open([PHP_BINARY, '-r', 'usleep(200000); $c = stream_socket_accept(STDIN, 5); fwrite($c, str_repeat("no TLS ", 10)); fclose($c);'], [0 => $server], $pipes);
            try {
                (new StreamClient())->post('https://' . $address, [], '', 5.0, 1.0);
            } catch (NetworkException $error) {
                $errors[] = $error->getMessage();
            }
            proc_close($process);
            fclose($server);
            try {
                (new StreamClient())->post('http://' . $address, [], '', 2.0, 1.0);
            } catch (NetworkException $error) {
                $errors[] = $error->getMessage();
            }

            return $errors;
        });

        self::assertCount(2, $errors);
        self::assertStringStartsWith('The TLS connection failed: ', $errors[0]);
        self::assertStringNotContainsString('no cause', $errors[0]);
        self::assertStringContainsString('Connection refused', $errors[1]);
    }
}
