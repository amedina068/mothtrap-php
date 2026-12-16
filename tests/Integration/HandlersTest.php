<?php

declare(strict_types=1);

namespace Rustybar\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Rustybar\Tests\Support\ReferenceServer;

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
     * @return array{0: int, 1: string}
     */
    private function runScript(string $script, string $memoryLimit = '64M'): array
    {
        $command = [PHP_BINARY, '-d', 'memory_limit=' . $memoryLimit, '-d', 'display_errors=stderr', __DIR__ . '/scripts/' . $script];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [
            'RUSTYBAR_URL' => ReferenceServer::url(),
            'RUSTYBAR_KEY' => ReferenceServer::SERVER_KEY,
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
}
