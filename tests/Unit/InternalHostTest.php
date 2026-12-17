<?php

declare(strict_types=1);

namespace Rustybar\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rustybar\Options;

/**
 * The http:// rule of Options::urlProblem(). The SDK accepts http:// only
 * for an internal host. The check reads the URL text only (audit P7).
 */
final class InternalHostTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function acceptedUrls(): iterable
    {
        yield 'https on a public host' => ['https://errors.example.com'];
        yield 'https on a public ip' => ['https://8.8.8.8'];

        yield 'localhost' => ['http://localhost:8000'];
        yield 'localhost in uppercase' => ['http://LOCALHOST'];
        yield 'localhost with a trailing dot' => ['http://localhost.'];
        yield 'scheme in uppercase' => ['HTTP://localhost'];

        yield 'compose service name' => ['http://rustybar'];
        yield 'compose service name with a port' => ['http://rustybar:8080'];
        yield 'compose service name in uppercase' => ['http://RUSTYBAR'];
        yield 'compose service name with a hyphen' => ['http://rusty-bar'];
        yield 'compose service name with an underscore' => ['http://rusty_bar'];

        yield 'test domain' => ['http://rustybar.test'];
        yield 'test domain with a trailing dot' => ['http://rustybar.test.'];
        yield 'internal domain' => ['http://rustybar.internal'];
        yield 'docker host name' => ['http://host.docker.internal:8000'];
        yield 'internal domain in mixed case' => ['http://RustyBar.Internal'];
        yield 'local domain' => ['http://rustybar.local'];
        yield 'localhost subdomain' => ['http://rustybar.localhost'];

        yield 'ipv4 loopback' => ['http://127.0.0.1:8000'];
        yield 'ipv4 loopback range' => ['http://127.1.2.3'];
        yield 'ipv4 10/8 start' => ['http://10.0.0.1'];
        yield 'ipv4 10/8 end' => ['http://10.255.255.255'];
        yield 'ipv4 172.16/12 start' => ['http://172.16.0.1'];
        yield 'ipv4 172.16/12 end' => ['http://172.31.255.255'];
        yield 'ipv4 192.168/16' => ['http://192.168.1.10:8000'];

        yield 'ipv6 loopback' => ['http://[::1]:8000'];
        yield 'ipv6 unique local fc' => ['http://[fc00::1]'];
        yield 'ipv6 unique local fd' => ['http://[fd12:3456:789a::1]'];
        yield 'ipv6 unique local in uppercase' => ['http://[FD00::1]'];
        yield 'ipv4-mapped private address' => ['http://[::ffff:10.0.0.1]'];
        yield 'ipv4-mapped loopback' => ['http://[::ffff:127.0.0.1]'];
    }

    #[DataProvider('acceptedUrls')]
    public function test_an_internal_or_https_url_is_accepted(string $url): void
    {
        self::assertNull(Options::urlProblem($url));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedUrls(): iterable
    {
        yield 'public name' => ['http://errors.example.com'];
        yield 'public name in uppercase' => ['http://ERRORS.EXAMPLE.COM'];
        yield 'public name with a trailing dot' => ['http://errors.example.com.'];
        yield 'test as a prefix' => ['http://test.example.com'];
        yield 'localhost as a prefix' => ['http://localhost.example.com'];
        yield 'internal as a middle label' => ['http://rustybar.internal.example.com'];
        yield 'private ip as a prefix of a name' => ['http://10.0.0.1.example.com'];
        yield 'single label with a trailing dot' => ['http://rustybar.'];
        yield 'top-level domain with a trailing dot' => ['http://ai.'];
        yield 'empty first label' => ['http://.internal'];
        yield 'encoded dot' => ['http://rustybar%2einternal'];

        yield 'public ipv4' => ['http://8.8.8.8'];
        yield 'below 172.16/12' => ['http://172.15.255.255'];
        yield 'above 172.16/12' => ['http://172.32.0.1'];
        yield 'next to 192.168/16' => ['http://192.169.0.1'];
        yield 'next to 10/8' => ['http://11.0.0.1'];
        yield 'unspecified ipv4' => ['http://0.0.0.0'];
        yield 'carrier-grade nat' => ['http://100.64.0.1'];
        yield 'link-local metadata' => ['http://169.254.169.254'];
        yield 'link-local ipv4' => ['http://169.254.0.1'];
        yield 'private ipv4 with a trailing dot' => ['http://10.0.0.1.'];

        yield 'hex ipv4' => ['http://0x7f000001'];
        yield 'hex metadata ipv4' => ['http://0xa9fea9fe'];
        yield 'decimal ipv4' => ['http://2130706433'];
        yield 'short ipv4' => ['http://127.1'];
        yield 'octal ipv4' => ['http://0177.0.0.1'];
        yield 'leading zero ipv4' => ['http://010.0.0.1'];

        yield 'link-local ipv6' => ['http://[fe80::1]'];
        yield 'link-local ipv6 in uppercase' => ['http://[FE80::1]'];
        yield 'link-local ipv6 end of range' => ['http://[febf::1]'];
        yield 'link-local ipv6 with a zone' => ['http://[fe80::1%25eth0]'];
        yield 'public ipv6' => ['http://[2001:db8::1]'];
        yield 'unspecified ipv6' => ['http://[::]'];
        yield 'ipv4-mapped metadata' => ['http://[::ffff:169.254.169.254]'];
        yield 'ipv4-mapped public address' => ['http://[::ffff:8.8.8.8]'];

        yield 'user info on an internal host' => ['http://user:pass@rustybar'];
        yield 'other scheme on an internal host' => ['ftp://rustybar'];
        yield 'no scheme' => ['rustybar'];
    }

    #[DataProvider('refusedUrls')]
    public function test_a_public_or_unsafe_url_is_refused(string $url): void
    {
        self::assertNotNull(Options::urlProblem($url));
    }
}
