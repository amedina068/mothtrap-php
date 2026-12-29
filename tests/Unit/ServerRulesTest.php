<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\Client;
use Mothtrap\Options;
use Mothtrap\Scrubber;
use Mothtrap\Transport\MemoryTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The scrubber of the SDK has the rules of the Mothtrap server. The files
 * filter-cases.json, short-words.json and usual-messages.json are copies of the
 * files in tests/fixtures/scrub of the server.
 */
final class ServerRulesTest extends TestCase
{
    /**
     * The cases that have another result after an event goes through the client.
     * The key is the name of the case.
     */
    private const DIFFERENCES = [
        'session data as an object and as a text' => 'PHP has no difference between a list and an object with the keys "0" and "1". So the full value of "auth" is filtered.',
        'a secret name at each depth' => 'The SDK keeps 3 levels of the extra data. The other levels become [Truncated].',
        'JSON text: a name that tells about a secret and holds none' => 'The SDK cuts a text of the extra data at 1024 characters.',
        'the number of a phone stays' => 'Version 0.9.0 filtered each number with 13 to 19 digits and a correct check digit.',
        'a text that is not JSON and not a form stays' => 'The text has a sensitive word, and no rule knows its form. See Rules::body().',
        'the value of a very long secret name is a secret' => 'The SDK cuts a key at 200 characters.',
    ];

    private static function fixture(string $name): mixed
    {
        return json_decode((string) file_get_contents(dirname(__DIR__) . "/Fixtures/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return iterable<string, array{array{name: string, place: string, input: mixed, expected: mixed, route?: string, hide_emails?: bool}}>
     */
    public static function cases(): iterable
    {
        $cases = self::fixture('filter-cases');
        self::assertIsArray($cases);
        foreach ($cases as $index => $case) {
            // Only a project of the server has the switch "Hide email addresses".
            if (is_array($case) && ! ($case['hide_emails'] ?? false)) {
                /** @var array{name: string, place: string, input: mixed, expected: mixed, route?: string} $case */
                yield "{$index} {$case['name']} ({$case['place']})" => [$case];
            }
        }
    }

    /**
     * The fields of an event with the input, and the path of the input in it.
     *
     * @return array{array<string, mixed>, list<string|int>}
     */
    private static function place(string $place, mixed $input, ?string $route): array
    {
        $crumb = ['timestamp' => '2026-12-24T10:39:59.000000Z', 'level' => 'info', 'type' => 'http'];

        return match ($place) {
            'context' => [['contexts' => ['app' => $input]], ['contexts', 'app']],
            'breadcrumb' => [['breadcrumbs' => [$crumb + ['data' => $input]]], ['breadcrumbs', 0, 'data']],
            'breadcrumb.category' => [['breadcrumbs' => [$crumb + ['category' => $input]]], ['breadcrumbs', 0, 'category']],
            'frame_vars' => [['exceptions' => [['type' => 'E', 'frames' => [['file' => 'a.php', 'line' => 1, 'in_app' => true, 'vars' => $input]]]]], ['exceptions', 0, 'frames', 0, 'vars']],
            'exception.type' => [['exceptions' => [['type' => $input]]], ['exceptions', 0, 'type']],
            'request.query', 'request.headers' => [['request' => [substr($place, 8) => $input]], ['request', substr($place, 8)]],
            'request.data' => [['request' => ['body' => $input]], ['request', 'body']],
            'url' => [['request' => ['url' => $input]] + ($route === null ? [] : ['transaction' => 'GET ' . $route]), ['request', 'url']],
            'message' => [['message' => ['formatted' => $input]], ['message', 'formatted']],
            'user.data' => [['user' => ['id' => '1', 'data' => $input]], ['user', 'data']],
            'extra', 'tags', 'transaction', 'logger', 'server_name' => [[$place => $input], [$place]],
            default => self::fail("The place {$place} is new."),
        };
    }

    private static function throughTheClient(string $place, mixed $input, ?string $route): mixed
    {
        $transport = new MemoryTransport();
        $client = new Client(new Options(['url' => 'https://errors.example.com', 'key' => 'mts_' . str_repeat('a', 32), 'transport' => $transport, 'request_body' => 'always']));
        [$fields, $path] = self::place($place, $input, $route);
        $client->captureEvent($fields + ['message' => ['formatted' => 'x']]);
        $client->flush();
        $value = json_decode(json_encode($transport->events()[0] ?? null, JSON_THROW_ON_ERROR), true);
        foreach ($path as $key) {
            $value = is_array($value) ? $value[$key] ?? null : null;
        }

        return $value;
    }

    /**
     * The server lets an email address stay in each text. The SDK filters it, as
     * version 0.9.0 did, because apps tell their users so. In the user, the
     * address stays, and also in a name that the app gives. In a key, only a body of
     * a request loses it.
     */
    private static function withoutEmails(mixed $value, string $place): mixed
    {
        if (in_array($place, ['user.data', 'logger', 'server_name', 'exception.type', 'breadcrumb.category'], true) || ! (is_string($value) || is_array($value))) {
            return $value;
        }
        if (is_string($value)) {
            return preg_replace('~(?<![\w.%+\-])[\w.%+\-]+(?:@|%40)[a-z0-9\-]+(?:\.[a-z0-9\-]+)*\.[a-z]{2,}~i', Scrubber::FILTERED, $value);
        }
        $result = [];
        foreach ($value as $key => $item) {
            $result[$place === 'request.data' && is_string($key) ? self::withoutEmails($key, $place) : $key] = self::withoutEmails($item, $place);
        }

        return $result;
    }

    /**
     * @param  array{name: string, place: string, input: mixed, expected: mixed, route?: string}  $case
     */
    #[DataProvider('cases')]
    public function test_a_case_has_the_result_of_the_server(array $case): void
    {
        $expected = self::withoutEmails($case['expected'], $case['place']);
        // An array of PHP has no empty object, so "{}" is "[]" here.
        $actual = self::throughTheClient($case['place'], $case['input'], $case['route'] ?? null);
        if (isset(self::DIFFERENCES[$case['name']]) && $case['place'] === 'request.data') {
            self::assertSame(Scrubber::FILTERED, $actual);

            return;
        }
        if (! isset(self::DIFFERENCES[$case['name']]) || $case['place'] !== 'extra') {
            self::assertSame($expected, $actual);

            return;
        }
        self::assertNotSame($expected, $actual, 'The case has no difference now. Remove it from the list.');
        self::assertIsArray($expected);
        if (isset($expected['auth'])) {
            $expected['auth'] = Scrubber::FILTERED;
        }
        if (isset($expected['imei'])) {
            $expected = array_fill_keys(array_keys($expected), Scrubber::FILTERED);
        }
        // The rules alone, with no limit of the SDK.
        self::assertSame($expected, (new Scrubber())->scrubDeep($case['input']));
    }

    public function test_the_list_of_differences_has_only_cases_of_the_server(): void
    {
        $names = [];
        foreach (self::cases() as [$case]) {
            $names[] = $case['name'];
        }

        self::assertSame([], array_values(array_diff(array_keys(self::DIFFERENCES), $names)));
        self::assertCount(383, $names);
    }

    public function test_a_short_word_in_a_usual_word_is_not_a_secret(): void
    {
        $table = self::fixture('short-words');
        self::assertIsArray($table);
        $scrubber = new Scrubber();
        foreach (['filtered' => Scrubber::FILTERED, 'stays' => 'x'] as $group => $expected) {
            self::assertIsArray($table[$group]);
            $names = array_values(array_filter($table[$group], is_string(...)));
            self::assertNotSame([], $names);

            self::assertSame(array_fill_keys($names, $expected), $scrubber->scrubDeep(array_fill_keys($names, 'x')));
        }
    }

    public function test_the_usual_messages_keep_their_meaning(): void
    {
        $messages = self::fixture('usual-messages');
        self::assertIsArray($messages);
        self::assertCount(146, $messages);
        $scrubber = new Scrubber();
        $changed = [];
        foreach ($messages as $message) {
            self::assertIsString($message);
            $clean = $scrubber->scrubText($message);
            if ($clean !== $message) {
                $changed[$message] = $clean;
            }
        }

        self::assertSame([
            '{"password":["The password field is required."]}' => '{"password":"[Filtered]"}',
            'E11000 duplicate key error collection: app.users index: email_1 dup key: { email: "a@b.co" }' => 'E11000 duplicate key error collection: app.users index: email_1 dup key: { email: "[Filtered]" }',
            'E11000 duplicate key error collection: app.sessions index: token_1 dup key: { token: "abc" }' => 'E11000 duplicate key error collection: app.sessions index: token_1 dup key: { token: "[Filtered]" }',
            'Key (session_id)=(5) is not present in table "sessions".' => 'Key (session_id)=([Filtered]) is not present in table "sessions".',
            'https://a.test/login?next=/x&code=5' => 'https://a.test/login?next=/x&code=[Filtered]',
            'https://a.test/items?key=price&sort=asc' => 'https://a.test/items?key=[Filtered]&sort=asc',
            'signature=invalid' => 'signature=[Filtered]',
            'Login error: password=empty' => 'Login error: password=[Filtered]',
        ], $changed);
    }

    /**
     * The places where the SDK filters more than the server. Each text has a
     * secret that the server lets stay.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function stricterRules(): iterable
    {
        $sig = 'https://prod-1.westus.logic.azure.com/x?sv=1.0';
        yield 'a quote in a part of a command line, as the shell writes it' => ['text', "'mysqldump' '--password=it'\\''s hunter2' 'shop'", "'mysqldump' '--password=[Filtered]' 'shop'"];
        yield 'the same with double quotes' => ['text', "mysqldump '--password=it'\"'\"'s hunter2' shop", "mysqldump '--password=[Filtered]' shop"];
        yield 'a query with no "="' => ['url', 'https://a.test/?4111111111111111', 'https://a.test/?[Filtered]'];
        yield 'a URL of a webhook that comes from JSON text' => ['url', $sig . '\u0026sig=aB-c_1', $sig . '\u0026sig=[Filtered]'];
        yield 'a URL of a webhook that comes from HTML' => ['body', "text={$sig}&amp;sig=aB-c_1", "text={$sig}&amp;sig=[Filtered]"];
        yield 'a token after a letter that is not ASCII' => ['text', 'é' . 'AKIA' . 'IOSFODNN7EXAMPLE', 'é[Filtered]'];
    }

    #[DataProvider('stricterRules')]
    public function test_the_sdk_filters_more_than_the_server(string $place, string $text, string $expected): void
    {
        $scrubber = new Scrubber();

        self::assertSame($expected, match ($place) {
            'url' => $scrubber->scrubUrl($text),
            'body' => $scrubber->scrubBody($text),
            default => $scrubber->scrubText($text),
        });
    }

    public function test_the_code_of_an_oauth_request_is_a_secret_in_a_context(): void
    {
        // The server filters it at each depth, but not at the first level of a context.
        self::assertSame(
            ['login' => ['grant_type' => 'authorization_code', 'code' => '[Filtered]']],
            (new Scrubber())->scrubContexts(['login' => ['grant_type' => 'authorization_code', 'code' => 'abc123']]),
        );
    }

    /**
     * The server has no rule for source lines. In code, a name such as "token"
     * is most times before an expression, so only a text is a secret.
     *
     * @return iterable<array{string, string}>
     */
    public static function sourceLines(): iterable
    {
        foreach ([
            '$token = $this->getTokenForRequest();', 'public function login(array $credentials = []): void', "'session' => ['driver' => 'redis'],",
            '$password = env(\'DB_PASSWORD\');', "trim(\$token, '=') => new InputOption(trim(\$token, '='), null)", "'auth' => \$this->token() . ':' . \$signature,", '"token=$token&password={$this->password}"',
            'if ($code === 5 && $key !== null) {', "\$this->option('--token') ?? \$default", 'return ["password" => $request->password];',
        ] as $line) {
            yield [$line, $line];
        }
        // The name "signature" tells about a secret, as in version 0.9.0.
        yield ["protected \$signature = 'config:clear';", "protected \$signature = '[Filtered]';"];
        yield ["\$password = 'hunter2';", "\$password = '[Filtered]';"];
        yield ["'password' => 'hunter2',", "'password' => '[Filtered]',"];
        yield ["new Redis('redis://app:hunter2@cache.internal:6379');", "new Redis('redis://app:[Filtered]@cache.internal:6379');"];
        yield ["{{ connect('password=hunter2') }}", "{{ connect('password=[Filtered]') }}"];
        yield ['new PDO("pgsql:host=db;user=app;password=hunter2", $a)', 'new PDO("pgsql:host=db;user=app;password=[Filtered]", $a)'];
        yield ["\$x = '" . 'ghp_' . str_repeat('a1B2', 9) . "';", "\$x = '[Filtered]';"];
    }

    #[DataProvider('sourceLines')]
    public function test_a_source_line_keeps_its_code(string $line, string $expected): void
    {
        self::assertSame($expected, (new Scrubber())->scrubLine($line));
    }

    public function test_the_rules_need_linear_time(): void
    {
        $scrubber = new Scrubber();
        $parts = [
            'password=', "password='a'b", "password='a'\\''b", 'token: ', '(token)=(', '{"password":', '[', '{"a":"', '\\"', '--token ', "'--token=", '<password>', '4 ', '4111 ', 'a:b@', '@', 'https://a:b@', '%40', 'code=1&',
            '&', '=', 'https://hooks.slack.com/services/', 'hook.a.', 'discord.com/api/webhooks/1/a ', 'AKIA', 'eyJ', 'eyJa.', '-----BEGIN PRIVATE KEY-----', '-----BEGIN PRIVATE KEY-----comment:' . str_repeat('aA', 5_000), "\u{e9}", 'cookie: a=b; ',
        ];
        foreach ($parts as $part) {
            self::assertLinear($scrubber, '', $part, ' make.com/x');
        }
    }

    /**
     * In each of these texts, one character is in two parts of a rule that are neighbors.
     */
    public function test_a_long_value_needs_linear_time(): void
    {
        $scrubber = new Scrubber();
        $begin = '-----BEGIN RSA PRIVATE KEY-----';
        foreach ([
            ['{"code":', '-', ''], ['h://a:', 'b/', '@x'], ['h://a:', 'b?', '@x'], ['h%3a%2f%2fa:', 'b%2f', '%40x'], ['m:/', '/:A', '@'], ['h://a@', 'b:c#', '@x'],
            [$begin, '+', ':'], [$begin, '=', ':'], [$begin, '\\', 'x'], [$begin . 'comment:', '\\', 'x'], [$begin . 'comment:', '\\n', 'x'], [$begin . 'comment:', "a\n", '...x'], [$begin . 'comment:', '+a', ':'],
        ] as [$start, $part, $end]) {
            self::assertLinear($scrubber, $start, $part, $end);
        }
    }

    private static function assertLinear(Scrubber $scrubber, string $start, string $part, string $end): void
    {
        $ratios = [];
        for ($try = 0; $try < 8; $try++) {
            $times = [];
            foreach ([20_000, 160_000] as $size) {
                $text = $start . str_repeat($part, intdiv($size, strlen($part))) . $end;
                $before = getrusage();
                $scrubber->scrubText($text);
                $scrubber->scrubBody($text);
                $after = getrusage();
                self::assertIsArray($before);
                self::assertIsArray($after);
                $times[] = ($after['ru_utime.tv_sec'] - $before['ru_utime.tv_sec']) * 1000 + ($after['ru_utime.tv_usec'] - $before['ru_utime.tv_usec']) / 1000;
            }
            // A rule with two loops needs 64 times the time for 8 times the text.
            if ($times[1] < 24 * $times[0] + 5) {
                return;
            }
            $ratios[] = round($times[1] / max($times[0], 0.001));
        }
        self::fail($start . $part . ' is not linear. The ratios of the times are ' . implode(', ', $ratios));
    }
}
