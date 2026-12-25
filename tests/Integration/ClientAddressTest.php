<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Integration;

use Mothtrap\Tests\Support\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The IP address of the client goes out by default, and one option turns it
 * off. A web server of PHP runs the page.
 */
final class ClientAddressTest extends TestCase
{
    private const ADDRESS = '203.0.113.9';

    /** @var resource|null */
    private static mixed $server = null;

    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        self::$port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/scripts/address.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($server);
        self::$server = $server;
        for ($end = microtime(true) + 5; microtime(true) < $end; usleep(20_000)) {
            $probe = @fsockopen('127.0.0.1', self::$port);
            if ($probe !== false) {
                fclose($probe);

                return;
            }
        }
        self::fail('The web server did not start.');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
    }

    /**
     * @param  array<string, mixed>  $case
     * @return array<mixed>
     */
    private function event(array $case): array
    {
        $context = stream_context_create(['http' => ['header' => "X-Forwarded-For: 198.51.100.1, 10.0.0.1\r\nUser-Agent: Mozilla/5.0"]]);
        $answer = file_get_contents('http://127.0.0.1:' . self::$port . '/?' . http_build_query(['case' => json_encode($case + ['options' => (object) [], 'address' => self::ADDRESS])]), false, $context);
        $event = json_decode((string) $answer, true);
        self::assertIsArray($event, (string) $answer);
        self::assertSame('Mozilla/5.0', $event['request']['headers']['User-Agent'] ?? 'Mozilla/5.0');
        Schema::assertValidEvent($event);

        return $event;
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>|null}>
     */
    public static function cases(): iterable
    {
        yield 'no user' => [[], ['ip_address' => self::ADDRESS]];
        yield 'a user' => [['user' => ['id' => 7]], ['id' => '7', 'ip_address' => self::ADDRESS]];
        yield 'IPv6' => [['address' => '2001:db8::9'], ['ip_address' => '2001:db8::9']];
        yield 'the address of the app wins' => [['user' => ['id' => 7, 'ip_address' => '198.51.100.7']], ['id' => '7', 'ip_address' => '198.51.100.7']];
        yield 'setUser(null)' => [['user' => null], null];
        yield 'an event with the user null' => [['event' => ['user' => null]], null];
        foreach ([false, 'false', '0', 'off', ''] as $off) {
            yield 'the option is ' . json_encode($off) => [['options' => ['send_user_ip' => $off], 'user' => ['id' => 7]], ['id' => '7']];
        }
        yield 'the option is off, and no user' => [['options' => ['send_user_ip' => false]], null];
        yield 'the option is off, and the app gives the address' => [['options' => ['send_user_ip' => false], 'user' => ['ip_address' => '198.51.100.7']], ['ip_address' => '198.51.100.7']];
        foreach (['ip_address', 'ipAddress', 'IPAddress', 'IP-Address', 'ip', 'client_ip', 'clientIp', 'user.ip', 'REMOTE_ADDR'] as $word) {
            yield "scrub_fields has {$word}" => [['options' => ['scrub_fields' => [$word]], 'user' => ['id' => 7]], ['id' => '7']];
        }
        yield 'scrub_fields, and no user' => [['options' => ['scrub_fields' => ['ip_address']]], null];
        yield 'scrub_fields, and the app gives the address' => [['options' => ['scrub_fields' => ['ip_address'], 'scrub' => false], 'user' => ['id' => 7, 'ip_address' => '198.51.100.7']], ['id' => '7']];
        yield 'scrub_fields has another name' => [['options' => ['scrub_fields' => ['zip', 'rfc', 'recipe', 'home_address']]], ['ip_address' => self::ADDRESS]];
        // nginx gives this text for a client on a Unix socket.
        yield 'a Unix socket' => [['address' => 'unix:'], null];
        yield 'no address' => [['address' => null], null];
        yield 'an empty address' => [['address' => ''], null];
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>|null  $expected
     */
    #[DataProvider('cases')]
    public function test_the_address_of_the_client(array $case, ?array $expected): void
    {
        $event = $this->event($case);

        self::assertSame($expected, $event['user'] ?? null);
        self::assertStringNotContainsString('X-Forwarded-For', (string) json_encode($event));
    }

    public function test_the_app_can_send_the_header_of_the_proxies(): void
    {
        $event = $this->event(['options' => ['send_user_ip' => false, 'request_headers' => ['x-forwarded-for']]]);

        self::assertSame('198.51.100.1, 10.0.0.1', $event['request']['headers']['X-Forwarded-For'] ?? null);
        self::assertArrayNotHasKey('user', $event);
    }
}
