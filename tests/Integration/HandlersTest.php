<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Integration;

use Mothtrap\Tests\Support\ReferenceServer;
use PHPUnit\Framework\TestCase;

/**
 * Runs small PHP scripts in their own process, so the handlers of the SDK
 * see a real uncaught exception, a real PHP warning and a real fatal error.
 */
final class HandlersTest extends TestCase
{
    protected function setUp(): void
    {
        ReferenceServer::url();
        ReferenceServer::reset();
    }

    /**
     * @param  list<string>  $arguments
     * @return array{0: int, 1: string}
     */
    private function runScript(string $script, string $memoryLimit = '64M', array $arguments = []): array
    {
        $command = [PHP_BINARY, '-d', 'memory_limit=' . $memoryLimit, '-d', 'display_errors=stderr', __DIR__ . '/scripts/' . $script, ...$arguments];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [
            'MOTHTRAP_URL' => ReferenceServer::url(),
            'MOTHTRAP_KEY' => ReferenceServer::SERVER_KEY,
            'PATH' => (string) getenv('PATH'),
        ]);
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stdout . $stderr];
    }

    public function test_an_uncaught_exception_is_sent_and_php_still_prints_it(): void
    {
        [$code, $output] = $this->runScript('uncaught.php');

        self::assertSame(255, $code);
        self::assertStringContainsString('Uncaught RuntimeException: uncaught in script', $output);
        $events = ReferenceServer::events();
        self::assertCount(1, $events);
        $exception = $events[0]['data']['exceptions'][0];
        self::assertSame('RuntimeException', $exception['type']);
        self::assertSame(['type' => 'php.exception_handler', 'handled' => false], $exception['mechanism']);
    }

    public function test_the_previous_exception_handler_still_runs(): void
    {
        [$code, $output] = $this->runScript('previous-handler.php');

        self::assertStringContainsString('previous handler ran', $output);
        self::assertCount(1, ReferenceServer::events());
    }

    public function test_a_warning_becomes_a_breadcrumb(): void
    {
        [, $output] = $this->runScript('warning.php');

        $event = ReferenceServer::events()[0]['data'] ?? null;
        self::assertIsArray($event, $output);
        $crumb = $event['breadcrumbs'][0];
        self::assertSame('php.error', $crumb['category']);
        self::assertSame('warning', $crumb['level']);
        self::assertStringContainsString('E_WARNING: Undefined variable $undefinedVariable', $crumb['message']);
        self::assertStringContainsString('E_USER_WARNING: a user warning', $event['breadcrumbs'][1]['message']);
    }

    public function test_a_memory_fatal_error_makes_a_synthetic_event(): void
    {
        [, $output] = $this->runScript('fatal-memory.php', '32M');

        $events = ReferenceServer::events();
        self::assertCount(1, $events, $output);
        $event = $events[0]['data'];
        self::assertSame('fatal', $event['level']);
        self::assertSame('E_ERROR', $event['exceptions'][0]['type']);
        self::assertSame(['type' => 'php.shutdown', 'handled' => false, 'synthetic' => true], $event['exceptions'][0]['mechanism']);
        self::assertStringContainsString('Allowed memory size', $event['exceptions'][0]['message']);
    }

    public function test_the_buffer_is_sent_at_shutdown(): void
    {
        $this->runScript('shutdown.php');

        $requests = ReferenceServer::requests();
        self::assertCount(1, $requests);
        self::assertCount(2, $requests[0]['batch']['items']);
    }

    public function test_the_session_is_closed_before_the_send_only_when_there_is_an_event(): void
    {
        self::assertSame([0, "open: no\nvalue: 1\n"], $this->runScript('session.php'));
    }

    public function test_the_values_of_a_destructor_are_in_the_session_when_the_sdk_does_not_close_it(): void
    {
        $folder = sys_get_temp_dir() . '/mothtrap-session-' . bin2hex(random_bytes(6));
        mkdir($folder, 0o700);
        $saved = [];
        foreach (['on' => [], 'off' => [], 'no event' => ['no event']] as $case => $more) {
            [$code] = $this->runScript('session-destructor.php', arguments: [$folder, $case === 'off' ? 'off' : 'on', ...$more]);
            self::assertSame(0, $code);
            $saved[$case] = (string) file_get_contents($folder . '/sess_test');
            unlink($folder . '/sess_test');
        }
        rmdir($folder);

        // The first value is the known limit. The README gives the option.
        self::assertSame([
            'on' => 'cart|s:4:"full";',
            'off' => 'cart|s:4:"full";late|s:3:"yes";',
            'no event' => 'cart|s:4:"full";late|s:3:"yes";',
        ], $saved);
    }

    public function test_the_exception_handler_of_the_app_runs_before_the_send(): void
    {
        self::assertSame([0, "app handler\nsend 50\n"], $this->runScript('crash-order.php'));
    }

    public function test_an_exit_or_a_fatal_error_in_before_send_does_not_stop_the_sdk(): void
    {
        [$code, $output] = $this->runScript('exit-in-before-send.php');
        self::assertSame([0, "sent: from the shutdown function of the app\n"], [$code, $output]);

        [$code, $output] = $this->runScript('fatal-in-before-send.php');
        self::assertSame(255, $code);
        self::assertStringContainsString('sent: Allowed memory size', $output);
    }
}
