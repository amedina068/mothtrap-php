<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Integration;

use Mothtrap\Tests\Support\ReferenceServer;
use PHPUnit\Framework\Attributes\DataProvider;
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
    private function runScript(string $script, string $memoryLimit = '64M', array $arguments = [], string $disabled = ''): array
    {
        $command = [PHP_BINARY, '-d', 'memory_limit=' . $memoryLimit, '-d', 'display_errors=stderr', '-d', 'disable_functions=' . $disabled, __DIR__ . '/scripts/' . $script, ...$arguments];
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

    /**
     * @return list<string>
     */
    private static function messages(): array
    {
        return array_map(
            static fn(array $item): string => $item['data']['message']['formatted'] ?? $item['data']['exceptions'][0]['message'],
            ReferenceServer::events(),
        );
    }

    /**
     * The functions of the SDK that read or change the host. Some hosts turn
     * them off.
     *
     * @return iterable<string, array{0: string, 1?: bool}>
     */
    public static function disabledFunctions(): iterable
    {
        foreach ([
            'getmypid', 'gethostname', 'php_uname', 'sys_get_temp_dir', 'getcwd', 'getenv', 'posix_geteuid',
            'ini_get', 'ini_set', 'error_log', 'error_reporting', 'error_get_last', 'debug_backtrace', 'headers_sent',
            'set_error_handler', 'restore_error_handler', 'set_exception_handler', 'session_status', 'session_write_close',
            'curl_init', 'curl_exec', 'curl_setopt', 'curl_setopt_array', 'curl_getinfo', 'curl_error', 'curl_reset',
            'gzencode', 'clearstatcache', 'is_dir', 'is_file', 'is_link', 'is_readable', 'realpath', 'lstat', 'filesize', 'filemtime', 'fileowner', 'fileperms',
            'mkdir', 'touch', 'tempnam', 'rename', 'unlink', 'scandir', 'fopen', 'fread', 'fwrite', 'fclose', 'flock', 'file_get_contents',
            'get_mangled_object_vars',
        ] as $function) {
            yield $function => [$function];
        }
        yield 'a shared host' => ['exec,shell_exec,proc_open,popen,curl_exec,getmypid,gethostname,php_uname,getenv,ini_set,ini_get,error_log,error_reporting,sys_get_temp_dir,posix_geteuid,set_time_limit'];
        // With no way to send, the app continues and the events are lost.
        yield 'no way to send' => ['curl_exec,stream_socket_client', false];
        yield 'no shutdown function' => ['register_shutdown_function', false];
    }

    #[DataProvider('disabledFunctions')]
    public function test_a_disabled_function_does_not_stop_the_app(string $functions, bool $arrives = true): void
    {
        [$code, $output] = $this->runScript('disabled-functions.php', arguments: [ReferenceServer::url(), ReferenceServer::SERVER_KEY], disabled: $functions);

        self::assertStringContainsString("the app runs\n", $output);
        self::assertStringNotContainsString('Fatal error', $output);
        self::assertSame(0, $code, $output);
        self::assertSame($arrives ? ['caught', 'a message'] : [], self::messages(), $output);
    }

    public function test_the_error_handler_of_the_app_gets_only_its_own_errors(): void
    {
        // Without its own error types, the SDK leaves an older handler alone.
        [$code, $output] = $this->runScript('older-error-handler.php');
        self::assertSame([0, "app: E_USER_WARNING\nthe app runs\n"], [$code, $output]);
        self::assertSame([], ReferenceServer::events()[0]['data']['breadcrumbs'] ?? []);

        // capture_error_types does not tell the types of the older handler.
        ReferenceServer::reset();
        [$code, $output] = $this->runScript('older-error-handler.php', arguments: ['capture']);
        self::assertSame([0, "app: E_USER_WARNING\nthe app runs\n"], [$code, $output]);
        self::assertCount(1, ReferenceServer::events());

        // With the error types of the handler, both get the same errors.
        ReferenceServer::reset();
        [$code, $output] = $this->runScript('older-error-handler.php', arguments: ['same types']);
        self::assertSame([0, "app: E_USER_WARNING\nthe app runs\n"], [$code, $output]);
        self::assertStringContainsString('E_USER_WARNING: a user warning', ReferenceServer::events()[0]['data']['breadcrumbs'][0]['message'] ?? '');
    }

    public function test_error_types_0_installs_no_error_handler(): void
    {
        [$code, $output] = $this->runScript('error-types-0.php');

        self::assertSame([0, "handler: none\n"], [$code, $output]);
        self::assertSame([], ReferenceServer::events()[0]['data']['breadcrumbs'] ?? []);
    }

    public function test_a_fatal_error_has_the_trace_of_php_8_5(): void
    {
        [, $output] = $this->runScript('fatal-in-function.php');

        $frames = ReferenceServer::events()[0]['data']['exceptions'][0]['frames'] ?? null;
        self::assertIsArray($frames, $output);
        $functions = array_map(static fn(array $frame): ?string => $frame['function'] ?? null, $frames);
        self::assertSame(PHP_VERSION_ID >= 80500 ? ['Report::build', 'Report::run', null] : [null], $functions);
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

    public function test_a_memory_that_is_full_of_small_strings_makes_an_event(): void
    {
        [, $output] = $this->runScript('fatal-memory-strings.php', '32M');

        self::assertCount(1, self::messages(), $output);
        self::assertStringContainsString('Allowed memory size', self::messages()[0]);
    }

    /**
     * @return iterable<string, array{string, string, int, list<string>}>
     */
    public static function lateExits(): iterable
    {
        // PHP 8.2 calls no exception handler here, and later versions call it one
        // time. Without it, the event is a fatal error with the text of PHP.
        $late = 'from the shutdown function';
        $fatal = 'Class Late contains 5 abstract methods';
        yield 'exit' => ['exit', 'message', 3, ['before']];
        yield 'exit after a crash' => ['exit', 'crash', 3, ['before', 'crash']];
        yield 'exit after a fatal error' => ['exit', 'fatal', 3, ['before', $fatal]];
        yield 'exit in the parent and in the child of a fork' => ['exit', 'fork', 3, ['child', 'before']];
        yield 'exit with no handlers' => ['exit', 'no handlers', 3, ['before']];
        yield 'exception' => ['throw', 'message', 255, ['before', $late]];
        yield 'exception after a crash' => ['throw', 'crash', 255, ['before', 'crash', $late]];
        yield 'exception after a fatal error' => ['throw', 'fatal', 255, ['before', $fatal, $late]];
        yield 'exception with no handlers' => ['throw', 'no handlers', 255, ['before']];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('lateExits')]
    public function test_the_events_arrive_when_a_shutdown_function_ends_the_script(string $end, string $before, int $exitCode, array $expected): void
    {
        [$code, $output] = $this->runScript('late-exit.php', arguments: [$end, $before]);

        self::assertSame($exitCode, $code, $output);
        $messages = self::messages();
        self::assertCount(count($expected), $messages, $output . implode("\n", $messages));
        foreach ($expected as $position => $message) {
            self::assertStringContainsString($message, $messages[$position]);
        }
        // One request for each process: the SDK does not send two times.
        self::assertCount($before === 'fork' ? 2 : 1, ReferenceServer::requests());
    }

    public function test_an_e_user_error_that_ends_the_script_makes_one_event(): void
    {
        foreach (['', 'capture'] as $case) {
            ReferenceServer::reset();
            [$code, $output] = $this->runScript('user-error.php', arguments: [$case]);
            self::assertSame(255, $code);
            self::assertStringNotContainsString('the app runs', $output);
            self::assertSame(['stop now'], self::messages(), $case);
        }

        $event = ReferenceServer::events()[0]['data'];
        self::assertSame('php.error_handler', $event['exceptions'][0]['mechanism']['type']);

        ReferenceServer::reset();
        self::assertSame(255, $this->runScript('user-error.php', arguments: ['app capture'])[0]);
        self::assertSame(['PHP: stop now'], array_values(array_filter(self::messages(), static fn(string $message): bool => ! str_contains($message, 'deprecated'))));

        ReferenceServer::reset();
        self::assertSame(0, $this->runScript('user-error.php', arguments: ['app handler'])[0]);
        self::assertSame([], self::messages());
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
