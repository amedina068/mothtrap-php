<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Integration;

use Mothtrap\Tests\Support\Fpm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The log lines of the SDK in a real PHP-FPM with its default settings. The
 * SDK sends after the end of the response, and there error_log() writes to
 * nothing.
 */
final class FpmLogTest extends TestCase
{
    private const SCRIPT = __DIR__ . '/scripts/fpm.php';

    private string $folder;

    private ?Fpm $fpm = null;

    protected function setUp(): void
    {
        $binary = Fpm::binary();
        if ($binary === null || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            self::markTestSkipped('This test needs the PHP-FPM of this PHP version, and a user that is not root.');
        }
        $this->folder = sys_get_temp_dir() . '/mothtrap-fpm-' . bin2hex(random_bytes(6));
        mkdir($this->folder, 0o700);
        $this->fpm = Fpm::start($binary, $this->folder);
    }

    protected function tearDown(): void
    {
        if ($this->fpm === null) {
            return;
        }
        $this->fpm->stop();
        foreach ([...glob($this->folder . '/mothtrap-*/*') ?: [], ...glob($this->folder . '/*') ?: []] as $path) {
            is_dir($path) ? rmdir($path) : @unlink($path);
        }
        rmdir($this->folder);
    }

    /**
     * Returns the text for the error log of the web server.
     */
    private function get(string $query): string
    {
        self::assertNotNull($this->fpm);
        $answer = $this->fpm->get(self::SCRIPT, $query, ['STORE_CALLS' => $this->folder . '/calls']);
        self::assertSame('page', $answer['body']);

        return $answer['log'];
    }

    /**
     * Asks for a page that loses its event. The worker keeps the line after the
     * end of the response, so this waits at most 2 seconds for the line.
     */
    private function getAndWait(string $query): string
    {
        $log = $this->get($query);
        for ($end = microtime(true) + 2; microtime(true) < $end; usleep(10_000)) {
            foreach (glob($this->folder . '/mothtrap-*/*.json') ?: [] as $file) {
                if (str_contains((string) @file_get_contents($file), ' UTC)')) {
                    return $log;
                }
            }
        }
        self::fail('The worker kept no line. Free bytes in the temporary folder: ' . disk_free_space($this->folder));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function losses(): iterable
    {
        yield 'pause' => ['down', 'Outage pause of 60 seconds for errors.example.com: network error, Connection refused. This send lost 1 event.'];
        yield 'refusal' => ['refused', 'The server errors.example.com refused the batch with 401 invalid_key'];
        yield 'a cause that is not UTF-8' => ['latin1', 'Outage pause of 60 seconds for errors.example.com: network error, Connexion refus'];
        yield 'rate limit' => ['limited', 'Rate limit of errors.example.com for 300 seconds'];
    }

    #[DataProvider('losses')]
    public function test_a_later_request_writes_the_line_one_time(string $answer, string $line): void
    {
        self::assertStringNotContainsString('[mothtrap]', $this->getAndWait('answer=' . $answer), 'The response is closed, so the line cannot be here.');
        $log = $this->get('');
        self::assertStringContainsString('[mothtrap] ' . $line, $log);
        self::assertSame(1, substr_count($log, '[mothtrap]'));

        self::assertStringNotContainsString('[mothtrap]', $this->get('') . $this->get('answer=' . $answer) . $this->get(''));
    }

    public function test_a_line_before_the_end_of_the_response_comes_at_once(): void
    {
        self::assertStringContainsString('The SDK has no URL or no key', $this->get('key=none'));
        self::assertStringNotContainsString('[mothtrap]', $this->get('key=none'));
    }

    public function test_a_healthy_request_never_calls_the_store_of_the_app(): void
    {
        foreach (['store=custom', 'store=custom&key=none', 'store=custom'] as $query) {
            $this->get($query);
        }

        self::assertFileDoesNotExist($this->folder . '/calls');
    }

    public function test_the_late_lines_do_not_need_the_store_of_the_app(): void
    {
        $this->getAndWait('store=custom&answer=down');
        self::assertStringContainsString('[mothtrap] Outage pause of 60 seconds', $this->get('store=custom'));

        self::assertStringNotContainsString('late', (string) file_get_contents($this->folder . '/calls'));
    }
}
