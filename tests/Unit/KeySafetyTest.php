<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use InvalidArgumentException;
use Mothtrap\Client;
use Mothtrap\Http\CurlClient;
use Mothtrap\Http\NetworkException;
use Mothtrap\Http\StreamClient;
use Mothtrap\Options;
use Mothtrap\Serializer;
use Mothtrap\Tests\Support\FakeHttpClient;
use Mothtrap\Transport\NullTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The repro cases of the security audit of 2026-12-16, P6 and P7: the
 * server key must not show in a dump, and must not travel in clear text.
 */
final class KeySafetyTest extends TestCase
{
    private const KEY = 'rbs_0123456789abcdef0123456789abcdef';

    /** @var list<string> */
    private array $logged = [];

    /**
     * @param  array<string, mixed>  $options
     */
    private function client(array $options = []): Client
    {
        return new Client(new Options($options + [
            'url' => 'https://errors.example.com',
            'key' => self::KEY,
            'release' => null,
            'project_root' => null,
            'http_client' => new FakeHttpClient(),
            'logger' => function (string $message): void {
                $this->logged[] = $message;
            },
        ]));
    }

    public function test_p6_a_dump_of_the_client_has_no_key(): void
    {
        $client = $this->client();
        ob_start();
        var_dump($client);
        $dump = (string) ob_get_clean();

        self::assertStringNotContainsString(self::KEY, print_r($client, true));
        self::assertStringNotContainsString(self::KEY, $dump);
        self::assertStringNotContainsString(self::KEY, (string) json_encode($client->options));
        self::assertStringNotContainsString(self::KEY, (string) json_encode(Serializer::value($client)));
        self::assertStringNotContainsString(self::KEY, (string) json_encode(Serializer::value(['options' => $client->options])));
        self::assertStringContainsString('[Filtered]', print_r($client->options, true));
        self::assertSame(self::KEY, $client->options->key);
    }

    public function test_p6_the_trace_of_an_options_error_has_no_key(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            new Options(['key' => self::KEY, 'not_an_option' => true]);
            self::fail('Options accepted an unknown option.');
        } catch (InvalidArgumentException $error) {
            $args = [];
            foreach ($error->getTrace() as $frame) {
                if (($frame['class'] ?? null) === Options::class) {
                    $args[] = $frame['args'] ?? [];
                }
            }
            self::assertNotSame([], $args);
            self::assertStringNotContainsString(self::KEY, print_r($args, true));
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function acceptedUrls(): iterable
    {
        yield 'https' => ['https://errors.example.com'];
        yield 'localhost' => ['http://localhost:8000'];
        yield 'ipv4 loopback' => ['http://127.0.0.1:8000'];
        yield 'ipv6 loopback' => ['http://[::1]:8000'];
        yield 'test domain' => ['http://mothtrap.test'];
        yield 'compose service name' => ['http://mothtrap:8000'];
        yield 'private ipv4' => ['http://172.18.0.5:8000'];
    }

    #[DataProvider('acceptedUrls')]
    public function test_p7_a_safe_url_is_accepted(string $url): void
    {
        $client = $this->client(['url' => $url]);

        self::assertTrue($client->isEnabled());
        self::assertSame([], $this->logged);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function serverKeys(): iterable
    {
        yield 'server key' => ['mts_0123456789abcdef0123456789abcdef'];
        yield 'server key from before the rename' => ['rbs_0123456789abcdef0123456789abcdef'];
    }

    #[DataProvider('serverKeys')]
    public function test_both_server_key_prefixes_are_accepted(string $key): void
    {
        $client = $this->client(['key' => $key]);

        self::assertTrue($client->isEnabled());
        self::assertSame([], $this->logged);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function browserKeys(): iterable
    {
        yield 'browser key' => ['mtp_0123456789abcdef0123456789abcdef'];
        yield 'browser key from before the rename' => ['rbp_0123456789abcdef0123456789abcdef'];
    }

    #[DataProvider('browserKeys')]
    public function test_a_browser_key_logs_an_error(string $key): void
    {
        $this->client(['key' => $key]);

        self::assertCount(1, $this->logged);
        self::assertStringContainsString('browser key', $this->logged[0]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedUrls(): iterable
    {
        yield 'http on a public host' => ['http://errors.example.com'];
        yield 'user info' => ['https://user:pass@errors.example.com'];
        yield 'user only' => ['https://user@errors.example.com'];
        yield 'other scheme' => ['ftp://errors.example.com'];
        yield 'no scheme' => ['errors.example.com'];
        yield 'test as a prefix' => ['http://test.example.com'];
        yield 'link-local metadata address' => ['http://169.254.169.254'];
        yield 'link-local ipv6' => ['http://[fe80::1]'];
    }

    #[DataProvider('refusedUrls')]
    public function test_p7_an_unsafe_url_turns_off_the_sdk(string $url): void
    {
        $http = new FakeHttpClient();
        $client = $this->client(['url' => $url, 'http_client' => $http]);
        $client->captureMessage('x');
        $client->flush();

        self::assertInstanceOf(NullTransport::class, $client->transport());
        self::assertFalse($client->isEnabled());
        self::assertSame([], $http->requests);
        self::assertCount(1, $this->logged);
        self::assertStringNotContainsString('user:pass', $this->logged[0]);
    }

    public function test_p7_curl_refuses_a_scheme_that_is_not_http(): void
    {
        if (! function_exists('curl_init')) {
            self::markTestSkipped('ext-curl is not loaded.');
        }
        $this->expectException(NetworkException::class);

        (new CurlClient())->post('file://' . __FILE__, [], '', 1.0, 1.0);
    }

    public function test_p7_the_stream_client_refuses_a_scheme_that_is_not_http(): void
    {
        $this->expectException(NetworkException::class);

        (new StreamClient())->post('file://' . __FILE__, [], '', 1.0, 1.0);
    }
}
