<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\Client;
use Mothtrap\Options;
use Mothtrap\Scrub\Budget;
use Mothtrap\Scrubber;
use Mothtrap\Transport\MemoryTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rules of the SDK are the rules of the server and the rules of version 0.9.0
 * together. Each secret here goes through a client.
 */
final class ScrubberUnionTest extends TestCase
{
    private const SECRET = 'Zq7Rk2Lm9Xp4Vt8Bn3Hs6Wd1Fg5Jc0';

    private const FORM = ['Content-Type' => 'application/x-www-form-urlencoded'];

    protected function tearDown(): void
    {
        Budget::$limit = Budget::EVENT;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $options
     * @return array<mixed>
     */
    private static function send(array $fields, array $options = []): array
    {
        $transport = new MemoryTransport();
        $client = new Client(new Options($options + ['url' => 'https://errors.example.com', 'key' => 'mts_' . str_repeat('a', 32), 'transport' => $transport, 'request_body' => 'always']));
        $client->captureEvent($fields + ['message' => ['formatted' => 'The payment failed']]);
        $client->flush();
        self::assertCount(1, $transport->events());

        return $transport->events()[0];
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function secrets(): iterable
    {
        $secret = self::SECRET;
        $github = 'ghp_' . $secret . 'a1B2c3';
        $line = static fn(string $line): array => ['exceptions' => [['type' => 'E', 'frames' => [['file' => 'a.php', 'line' => 1, 'in_app' => true, 'context' => ['line' => $line]]]]]];

        yield 'a form body with a token and no "="' => [['request' => ['body' => "a=1&{$github}&b=2", 'headers' => self::FORM]]];
        yield 'a form body with a token as the key' => [['request' => ['body' => "{$github}=1&b=2", 'headers' => self::FORM]]];
        yield 'a form body that is JSON text' => [['request' => ['body' => '{"password":"' . $secret . '"}', 'headers' => self::FORM]]];
        yield 'a form body that is JSON text, as PHP reads it' => [['request' => ['body' => ['{"password":"' . $secret . '"}' => ''], 'headers' => self::FORM]]];
        yield 'a query with a token as the key' => [['request' => ['query' => [$github => '']]]];
        yield 'a private key in a form body' => [['request' => ['body' => "-----BEGIN PRIVATE KEY-----\nMIIEvQIBADANBgkqhkiG9w0B{$secret}==\n-----END PRIVATE KEY-----", 'headers' => self::FORM]]];
        yield 'a body that starts as a URL with a login' => [['request' => ['body' => "postgres://admin:{$secret}@host/app?sslmode=require"]]];
        yield 'a body that is a URL, with "?" in the password' => [['request' => ['body' => "postgres://admin:a?{$secret}@host/app?sslmode=require"]]];
        yield 'a body that is a URL with a code' => [['request' => ['body' => "https://a.test/callback?code={$secret}"]]];
        yield 'a URL with a login in the path of a URL' => [['request' => ['url' => 'https://a.test/fetch/' . rawurlencode("https://user:{$secret}@host/x")]]];
        yield 'a login after a private key' => [['request' => ['body' => 'a=' . str_replace('%2F', '/', rawurlencode("-----BEGIN PRIVATE KEY-----\nMIIEvQIBADANBgkqhkiG9w0B\n-----END PRIVATE KEY-----\npostgres://a:{$secret}@host/x")), 'headers' => self::FORM]]];
        yield 'a token in the place of the user' => [['extra' => ['remote' => "https://{$secret}:x-oauth-basic@github.com/acme/repo"]]];
        yield 'a token before a host with a path' => [['extra' => ['remote' => "{$secret}@github.com/acme/repo"]]];
        yield 'a login in the user, before a host with a port' => [['user' => ['id' => 1, 'proxy' => "admin:{$secret}@proxy:8080"]]];
        yield 'a login in the user, before a host with no dot' => [['user' => ['id' => 1, 'proxy' => "admin:{$secret}@proxy"]]];
        yield 'a login in the user, after "//"' => [['user' => ['id' => 1, 'proxy' => "//admin:{$secret}@proxy"]]];
        yield 'a context with the name of a secret' => [['contexts' => ['password' => ['value' => $secret]]]];
        yield 'a random text in "key"' => [['extra' => ['key' => $secret]]];
        yield 'a random text in "code"' => [['extra' => ['oauth_result' => ['code' => $secret]]]];
        yield 'a random text in an object with the name "key"' => [['extra' => ['key' => ['v' => $secret]]]];
        yield 'a random text in an object with the name "key", in JSON' => [['extra' => ['a' => '{"key":{"v":"' . $secret . '"}}']]];
        yield 'a source line with a text' => [$line("\$signature = '{$secret}';")];
        yield 'a source line of a script' => [$line("curl -d token={$secret} https://a.test")];
        yield 'a source line with an option' => [$line("mysql --password {$secret}")];
        yield 'a source line with an option in quotes' => [$line("mysql --password \"{$secret}\"")];
        yield 'a source line with an option in a text' => [$line("exec(\"--password '{$secret}'\")")];
        yield 'a quote in the secret' => [['extra' => ['raw' => '"{\"password\":\"hun"' . $secret . '\"}"']]];
        foreach (["Proc-Type: 4,ENCRYPTED\nDEK-Info: AES-128-CBC,0123456789ABCDEF0123456789ABCDEF\n\n", "Version: 1\nComment: a-b c\n\n", "X-Made-By: a tool\n\n"] as $index => $lines) {
            $key = "-----BEGIN RSA PRIVATE KEY-----\n{$lines}MIIEowIBAAKCAQEA{$secret}";
            yield "a private key with header lines and no end {$index}" => [['extra' => ['a' => $key]]];
            yield "a private key with header lines and no end, in JSON {$index}" => [['extra' => ['a' => '{"a":' . self::json($key) . '}']]];
            yield "a private key with header lines and a cut {$index}" => [['extra' => ['a' => str_repeat('. ', 380) . $key . str_repeat("\nMIIEowIBAAKCAQEA{$secret}", 200) . "\n-----END RSA PRIVATE KEY-----"]]];
        }
        yield 'JSON text with no end' => [['extra' => ['raw' => '{"password":"' . $secret]]];
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    #[DataProvider('secrets')]
    public function test_a_secret_stays_in_the_app(array $fields): void
    {
        $event = self::json(self::send($fields));

        self::assertStringNotContainsString(self::SECRET, $event);
        self::assertStringContainsString(Scrubber::FILTERED, $event);
    }

    public function test_an_auth_object_and_a_session_object_keep_their_fields(): void
    {
        $event = self::send(['extra' => ['auth' => ['guard' => 'web', 'token' => 'a1'], 'session' => ['theme' => 'dark', 'password' => 'a2']], 'contexts' => ['session' => ['theme' => 'dark']]]);

        self::assertSame(['auth' => ['guard' => 'web', 'token' => '[Filtered]'], 'session' => ['theme' => 'dark', 'password' => '[Filtered]']], $event['extra']);
        self::assertSame(['theme' => 'dark'], $event['contexts']['session']);
    }

    public function test_a_usual_text_with_an_address_stays_in_the_user(): void
    {
        $data = ['c' => 'ana@example.com', 'e' => 'http://localhost:3000/@fs/app.js', 'i' => 4111111];

        self::assertSame($data, self::send(['user' => ['id' => 1] + $data])['user']['data']);
        self::assertSame(['card' => Scrubber::FILTERED], self::send(['user' => ['id' => 1, 'card' => 4111111111111111]])['user']['data']);
    }

    public function test_a_deep_body_does_not_lose_the_event(): void
    {
        foreach (['[', '{"a":', '[{"password":', '"', '\\"'] as $part) {
            $body = str_repeat($part, intdiv(4096, strlen($part)));
            foreach ([['request' => ['body' => $body]], ['request' => ['body' => $body, 'headers' => self::FORM]], ['extra' => ['raw' => $body]], ['message' => ['formatted' => $body]]] as $fields) {
                self::assertArrayHasKey('message', self::send($fields));
            }
        }
    }

    public function test_a_limit_of_pcre_filters_the_text_and_keeps_the_event(): void
    {
        $names = ['pcre.backtrack_limit' => '20', 'pcre.jit' => '0'];
        $before = array_map(static fn(string $name): string => (string) ini_get($name), array_combine(array_keys($names), array_keys($names)));
        try {
            foreach ($names as $name => $value) {
                ini_set($name, $value);
            }
            $events = [];
            foreach (self::secrets() as $name => [$fields]) {
                $events[$name] = self::send($fields);
            }
        } finally {
            foreach ($before as $name => $value) {
                ini_set($name, $value);
            }
        }
        foreach ($events as $name => $event) {
            self::assertStringNotContainsString(self::SECRET, self::json($event), $name);
            self::assertNotEmpty($event['message']);
        }
    }

    public function test_an_event_has_one_limit_for_its_texts(): void
    {
        $rows = array_fill(0, 100, str_repeat('--password ' . self::SECRET . ' @:', 200));
        $event = self::send(['extra' => ['a' => $rows, 'b' => ['c' => $rows]], 'tags' => ['release' => 'one']]);

        self::assertSame('The payment failed', $event['message']['formatted']);
        self::assertSame(['release' => 'one'], $event['tags']);
        self::assertStringContainsString(Budget::TRUNCATED, self::json($event));
        self::assertStringNotContainsString(self::SECRET, self::json($event));

        // Long texts leave some space for the short texts after them.
        $event = self::send(['extra' => ['a' => array_fill(0, 90, str_repeat('The user opened the cart. ', 200)), 'plan' => 'pro']]);
        self::assertSame(Budget::TRUNCATED, $event['extra']['a'][89]);
        self::assertSame('pro', $event['extra']['plan']);

        // A number has no text to read, so it stays after the limit. The rules for its key still apply.
        $event = self::send(['extra' => ['a' => $rows, 'b' => ['c' => $rows]], 'contexts' => ['app' => ['rows' => $rows, 'own' => 1, 'rate' => 0.5, 'pin' => 4821]]]);
        self::assertSame(['own' => 1, 'rate' => 0.5, 'pin' => Scrubber::FILTERED], array_slice($event['contexts']['app'], 1));

        // The next event has its own limit.
        self::assertSame(['a' => 'text'], self::send(['extra' => ['a' => 'text']])['extra']);
    }

    public function test_the_data_of_the_request_does_not_use_the_limit_of_the_app(): void
    {
        $marks = str_repeat('@', 14_000);
        $app = ['extra' => ['plan' => 'pro', 'rows' => array_fill(0, 50, str_repeat('The user opened the cart. ', 30))], 'contexts' => ['cart' => ['items' => 3, 'note' => 'gift']], 'tags' => ['region' => 'mx']];
        foreach ([[], ['body' => str_repeat('password=', 7_000)], ['query' => str_repeat('a=b&', 10_000)]] as $request) {
            $event = self::send($app + ['request' => $request + ['url' => 'https://a.test/x', 'headers' => ['User-Agent' => $marks, 'Referer' => $marks, 'X-A' => $marks]]]);

            self::assertSame('The payment failed', $event['message']['formatted']);
            self::assertSame($app, array_intersect_key($event, $app));
        }
        // The app cannot use the limit of the request.
        $event = self::send(['extra' => ['rows' => array_fill(0, 100, str_repeat($marks, 3))], 'request' => ['url' => 'https://a.test/x?token=' . self::SECRET]]);

        self::assertSame('https://a.test/x?token=[Filtered]', $event['request']['url']);
    }

    public function test_a_breadcrumb_that_did_not_fit_is_complete_in_the_next_event(): void
    {
        $transport = new MemoryTransport();
        $client = new Client(new Options(['url' => 'https://errors.example.com', 'key' => 'mts_' . str_repeat('a', 32), 'transport' => $transport]));
        $client->addBreadcrumb('The user opened the cart');
        Budget::$limit = 0;
        $client->captureMessage('one');
        Budget::$limit = Budget::EVENT;
        $client->captureMessage('two');
        $client->flush();

        self::assertSame(
            [Budget::TRUNCATED, 'The user opened the cart'],
            array_map(static fn(array $event): mixed => $event['breadcrumbs'][0]['message'], $transport->events()),
        );
    }

    public function test_a_cut_does_not_send_a_part_of_a_secret(): void
    {
        $secrets = ['ghp_' . self::SECRET . 'a1B2c3', '--password ' . self::SECRET, 'postgres://a:' . self::SECRET . '@host/x', '{"password":"' . self::SECRET . '"}'];
        // The rules make this text shorter, so the cut moves to the text after it.
        $key = "-----BEGIN PRIVATE KEY-----\n" . str_repeat('QUJDREVGR0hJSktMTU5PUFFSU1RVVldYWVo0NTY3ODkw', 15) . "\n-----END PRIVATE KEY-----\n";
        foreach ($secrets as $secret) {
            foreach ([['', 1024], [$key, 1024], [$key, 1024 + strlen($key)]] as [$head, $size]) {
                foreach (range(8, strlen($secret), 6) as $kept) {
                    $text = $head . str_repeat('.', max(0, $size - strlen($head) - $kept)) . ' ' . $secret . ' tail';
                    $event = self::json(self::send(['extra' => ['a' => $text], 'request' => ['body' => 'a=' . rawurlencode($text), 'headers' => self::FORM]]));

                    self::assertStringNotContainsString(substr(self::SECRET, 0, 8), $event, "{$secret} at {$kept}");
                }
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function keysWithOtherText(): iterable
    {
        $lines = ['-----BEGIN RSA PRIVATE KEY-----', 'proc-type: 4,encrypted', '', 'MIIEowIBAAKCAQEA' . self::SECRET, 'x' . self::SECRET];
        $join = static fn(string $before, string $after, string $glue = "\n"): string => implode($glue, array_map(static fn(string $line): string => $before . $line . $after, $lines));

        yield 'the time of a log' => [$join('2026-12-28 10:00:00 INFO ', '')];
        yield 'a quote' => [$join('> ', '')];
        yield 'strings in code' => [$join("'", "\\n'", " +\n")];
        yield 'strings of a list' => ["[\n" . $join("  '", "'", ",\n")];
        yield 'a header in lower case' => [$join('', '')];
        yield 'one line' => [$join('', '', ' ')];
        yield 'a key that a limit cut' => ["-----BEGIN PRIVATE KEY-----\n" . substr(self::SECRET, 0, 9) . '...'];
    }

    #[DataProvider('keysWithOtherText')]
    public function test_a_private_key_with_no_end_line_stays_in_the_app(string $text): void
    {
        $event = self::json(self::send(['message' => ['formatted' => $text], 'extra' => ['a' => $text], 'request' => ['body' => $text]]));

        self::assertStringNotContainsString(substr(self::SECRET, 0, 9), $event);
        self::assertStringNotContainsString('MIIE', $event);
    }

    public function test_a_text_about_the_start_line_of_a_private_key_stays(): void
    {
        foreach ([
            'The file must start with -----BEGIN PRIVATE KEY-----. Look at /etc/ssl/private/Key01.pem',
            'No -----BEGIN PRIVATE KEY----- line: the file is empty',
            'InvalidArgumentException: -----BEGIN PRIVATE KEY----- in OpenSslKeyReaderException',
        ] as $text) {
            self::assertSame(['a' => $text], self::send(['extra' => ['a' => $text]])['extra']);
        }
    }

    public function test_a_name_with_a_path_or_an_option_has_its_value_filtered(): void
    {
        $scrubber = new Scrubber();
        foreach (['/prod/db/password: ', 'config/passphrase: ', '@refreshToken: ', '/db/password:', '--password=>', '--clave ', '--user[clave] '] as $name) {
            self::assertSame("No {$name}[Filtered] here", $scrubber->scrubText("No {$name}" . self::SECRET . ' here'));
        }
        foreach (['GET http://my-secret:8200/v1', 'http://a-token:80', '/password: Required'] as $text) {
            self::assertSame($text, $scrubber->scrubText($text));
        }
    }

    public function test_a_word_in_any_part_of_a_text_body_filters_the_body(): void
    {
        foreach (["bob x1\n", "<a>bob x1</a>\n", "[bob, x1]\n", "{bob: x1}\n", "{\"a\": \"x1\"\n"] as $start) {
            foreach ([10, 68, 69, 70, 100, 1_000] as $count) {
                $text = $start . str_repeat("a line of text\n", $count);
                self::assertSame('[Filtered]', self::send(['request' => ['body' => $text . 'the password is above']])['request']['body'], "{$start} {$count}");
                self::assertStringStartsWith($start, self::send(['request' => ['body' => $text]])['request']['body']);
            }
        }
        $form = implode('&', array_map(static fn(int $index): string => "a{$index}=text", range(0, 500))) . '&password=x';
        self::assertStringStartsWith('a0=text&a1=text', self::send(['request' => ['body' => $form, 'headers' => self::FORM]])['request']['body']);
    }

    public function test_the_headers_and_the_body_have_their_own_limits(): void
    {
        $marks = str_repeat('@:', 512);
        $request = ['url' => 'https://a.test/x', 'headers' => ['Accept' => 'a/b'], 'body' => ['plan' => 'pro']];

        $event = self::send(['request' => ['headers' => array_fill_keys(['User-Agent', 'Referer', 'Origin', 'X-A', 'X-B', 'X-C'], str_repeat($marks, 14))] + $request]);
        self::assertSame(['plan' => 'pro'], $event['request']['body']);
        self::assertContains('[Truncated]', $event['request']['headers']);

        $event = self::send(['request' => ['body' => array_fill_keys(array_map(static fn(int $index): string => "k{$index}", range(1, 100)), $marks)] + $request]);
        self::assertSame(['Accept' => 'a/b'], $event['request']['headers']);
        self::assertSame('https://a.test/x', $event['request']['url']);
        self::assertContains('[Truncated]', $event['request']['body']);
    }

    public function test_the_source_does_not_need_an_optional_extension(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            // PHP can have no "ctype" extension. composer.json does not ask for it.
            self::assertDoesNotMatchRegularExpression('~(?<![\w>:])ctype_\w+\(~', (string) file_get_contents($file->getPathname()), $file->getPathname());
        }
    }
}
