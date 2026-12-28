<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Closure;
use Mothtrap\Scrubber;
use Mothtrap\Tests\Fixtures\ReferenceScrubber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScrubberTest extends TestCase
{
    /**
     * @return iterable<array{string, bool}>
     */
    public static function keys(): iterable
    {
        yield ['password', true];
        yield ['X-Api-Key', true];
        yield ['access-key', true];
        yield ['Client Secret', true];
        yield ['session_id', true];
        yield ['Authorization', true];
        yield ['credit_card', true];
        yield ['email', false];
        yield ['order_id', false];
        // Audit P3 and P6: the words of the SDK that the server does not have yet.
        yield ['signature', true];
        yield ['X-Hub-Signature', true];
        yield ['id_jwt', true];
        yield ['bearer', true];
        yield ['PHPSESSID', true];
        yield ['sentry_dsn', true];
        yield ['sig', true];
        yield ['url_sig', true];
        yield ['otp', true];
        yield ['otp_code', true];
        yield ['pin', true];
        yield ['card.pin', true];
        yield ['sid', true];
        yield ['code', true];
        yield ['user[code]', true];
        yield ['key', true];
        yield ['config.key', true];
        // A short word matches only a whole part of the key.
        yield ['status_code', false];
        yield ['zip_code', false];
        yield ['cache_key', false];
        yield ['shipping', false];
        yield ['design', false];
        yield ['inside', false];
        yield ['footprint', false];
        yield ['pass', true];
        yield ['user_pass', true];
        yield ['MAIL_PASS', true];
        yield ['dbPass', true];
        yield ['passphrase', true];
        yield ['credential', true];
        yield ['license_key', true];
        yield ['encryption_key', true];
        yield ['encryptionKey', true];
        yield ['accessKey', true];
        yield ['recovery_codes', true];
        yield ['cvc', true];
        yield ['card.cvc', true];
        yield ['card[cvc]', true];
        yield ['cardPin', true];
        yield ['clave', true];
        yield ['contraseña', true];
        // Normal words that contain these words.
        yield ['compass', false];
        yield ['passenger', false];
        yield ['pass_rate', false];
        foreach (['cvc_check', 'cvc_code', 'cvcCode', 'card.cvc_check', 'passcode', 'user_passcode', 'devicePasscode', 'pass_code', 'passCode', 'pass-code',
            'login[pass_code]', 'otpcode', 'user_otpcode', 'cc_number', 'ccNumber', 'cc[number]', 'payment.cc_number'] as $key) {
            yield [$key, true];
        }
        foreach (['compass_code', 'acc_number', 'accNumber', 'pass_rate', 'pass_count', 'cc_type', 'cc', 'number', 'zip_code'] as $key) {
            yield [$key, false];
        }
        yield ['bypass', false];
        yield ['clave_producto', false];
        yield ['card', false];
        yield ['cardId', false];
        yield ['salt', false];
        yield ['statusCode', false];
        yield ['cacheKey', false];
        // An acronym before a word is its own part.
        yield ['DBPass', true];
        yield ['DBPASS', true];
        yield ['SMTPPass', true];
        yield ['APIKey', true];
        yield ['userOTPCode', true];
        // Usual words that contain a word of the rules.
        foreach (['author', 'Author', 'authors', 'author_id', 'authorId', 'co_author', 'book[author]', 'authored_by', 'authority',
            'token_count', 'tokenCount', 'usage.token_count', 'usage[token_count]', 'session_minutes', 'sessionMinutes', 'session_lifetime',
            'country_code', 'currency_code', 'postal_code', 'error_code', 'country[code]', 'currency.code', 'billing_country[code]', 'errors.code',
            'boarding_pass', 'boardingPass', 'sort_key', 'sort[key]', 'cache.key'] as $key) {
            yield [$key, false];
        }
        foreach (['authorization', 'Proxy-Authorization', 'authorisation', 'auth_token', 'auth', 'oauth', 'authorize_url', 'authenticated', 'author_token', 'author[password]',
            'authorizacion', 'authorizacion_id', 'authorizor', 'authorizador', 'authorisor', 'authorizable', 'authoriz', 'AUTHORIZACION', 'author_ization', 'author-ized', 'AUTHOR_IS', 'authorIzador',
            'oauth_author', 'access_code', 'accessCode', 'security_code', 'verification_code', 'otp_code', 'session_id', 'session', 'token', 'tokens', 'auth_token_count',
            'csrf_token_count', 'token_counter', 'token_count_secret', 'coupon[code]', 'sort_pass', 'api.key', 'boarding_password'] as $key) {
            yield [$key, true];
        }
    }

    public function test_a_word_in_the_middle_of_a_usual_name_does_not_filter_it(): void
    {
        $scrubber = new Scrubber();
        $sent = [
            // ssn
            'className', 'classname', 'class_name', 'classNames', 'CLASSNAME', 'businessName', 'processName', 'accessNumber', 'passName', 'addressNumber', 'witnessName',
            // dsn
            'goodsName', 'fieldsName', 'fieldsname', 'recordsNumber', 'adsNumber', 'kidsName', 'accessnumber', 'fieldsnumber', 'classnotes', 'witnesskey', 'carelessness', 'cssName', 'rssName',
            // auth, sessid and session
            'authentic', 'isAuthentic', 'authenticityScore', 'assessId', 'assessID', 'riskAssessId', 'possession', 'ballPossession',
            // secret
            'secretary', 'Secretary', 'secretaries', 'secretaryName', 'secretary_id', 'secretaria', 'secretarias', 'secretario', 'secretarios', 'SECRETARIO', 'secretariat', 'secretariats',
            'subsecretaria', 'secretaria[nombre]', 'secretariaNombre', 'secretary2',
        ];
        $filtered = [
            'ssn', 'user_ssn', 'userSsn', 'userSSN', 'user[ssn]', 'ssn2', 'ssnNumber', 'ssn_last4', 'last4SSN', 'SSNs', 'SSNo', 'SSNumber', 'authorssn',
            // A part starts or ends with the word.
            'userssn', 'last4ssn', 'ssnlast4', 'ssnhash', 'userssns', 'USERSSN', 'userssnlast4', 'customerssnnumber', 'customerssnid', 'DBSSNID', 'mysqldsnid', 'patientssnhash', 'USERSSNENCRYPTED', 'mysqldsnurl', 'sentrydsnurl', 'CANVASSESSID', 'atlassessid', 'riskassessid', 'mysqldsn', 'MYSQLDSN', 'dbdsn', 'dsnurl', 'replicadsns', 'form[userssn]',
            'dsn', 'DSNs', 'sentry_dsn', 'SENTRY_DSN', 'databaseDsn', 'dsnUrl', 'db[dsn]', 'dsn2',
            'auth', 'authentication', 'authenticated', 'authenticator', 'authenticity_token', 'authentification', 'PHPSESSID', 'sessid', 'assess_session', 'posSession', 'pos_session', 'possession_token',
            'secret', 'secretary_token', 'secretaryToken', 'secretaria_password', 'secretaria[clave]', 'secretaryname', 'secretariado', 'secretAries', 'secret_arial', 'client_secretary_secret',
        ];
        foreach ([[$sent, false], [$filtered, true]] as [$keys, $expected]) {
            self::assertSame([], array_values(array_filter($keys, static fn(string $key): bool => $scrubber->isSensitive($key) !== $expected)));
        }
        self::assertSame("className='App' ssn='[Filtered]'", $scrubber->scrubText("className='App' ssn='123'"));
    }

    public function test_the_parent_tells_if_a_code_or_a_key_is_a_usual_word(): void
    {
        self::assertSame([
            'country' => ['code' => 'MX'],
            'errors' => [['code' => 'E1']],
            'sort' => ['key' => 'name'],
            'coupon' => ['code' => '[Filtered]'],
            'code' => '[Filtered]',
        ], (new Scrubber())->scrubDeep([
            'country' => ['code' => 'MX'],
            'errors' => [['code' => 'E1']],
            'sort' => ['key' => 'name'],
            'coupon' => ['code' => 'SAVE'],
            'code' => 'abc',
        ]));
        self::assertSame(['country' => ['code' => '[Filtered]']], (new Scrubber(['code']))->scrubDeep(['country' => ['code' => 'MX']]));
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function parents(): iterable
    {
        yield 'objects and lists' => [['country' => ['code' => 'MX'], 'errors' => [['code' => 'E1'], ['code' => 'E2']], 'sort' => ['key' => 'name'], 'coupon' => ['code' => 'S1'], 'code' => 'S2']];
        yield 'after the end of an object' => [['country' => ['x' => ['y' => 1], 'code' => 'MX'], 'code' => 'S1', 'user' => ['country' => ['code' => 'MX'], 'code' => 'S2']]];
        yield 'lists in lists' => [['errors' => [[['code' => 'E1']], ['a' => [['code' => 'S1']]], ['code' => 'E2']]]];
        yield 'numbers as keys' => [['errors' => ['7' => ['code' => 'E1'], '07' => ['code' => 'S1'], '-0' => ['code' => 'S2'], '-3' => ['code' => 'E3']]]];
        yield 'a value before the object' => [['country' => 'x', 'a' => ['code' => 'S1'], 'status' => null, 'b' => [['code' => 'S2']]]];
        yield 'json text in a value' => [['country' => '{"code":"MX"}', 'coupon' => '{"code":"S1"}', 'errors' => ['[{"code":"E1"}]']]];
        yield 'a list at the top' => [[['country' => ['code' => 'MX']], ['code' => 'S1']]];
        yield 'signs in the values' => [['country' => ['name' => 'a}]{["', 'code' => 'MX'], 'x' => ['v' => '}', 'code' => 'S1']]];
        yield 'camel case and other keys' => [['lastException' => ['Code' => 'E1', 'password' => 'S1'], 'cache' => ['key' => 'k1', 'code' => 'S2']]];
    }

    /**
     * @param  array<mixed>  $data
     */
    #[DataProvider('parents')]
    public function test_an_array_and_its_json_text_give_the_same_result(array $data): void
    {
        $scrubber = new Scrubber();
        $clean = $scrubber->scrubDeep($data);
        self::assertDoesNotMatchRegularExpression('/S[12]/', (string) json_encode($clean));
        foreach ([0, JSON_PRETTY_PRINT, JSON_HEX_QUOT, JSON_UNESCAPED_SLASHES] as $flags) {
            $json = (string) json_encode($data, $flags);
            foreach ([$scrubber->scrubDeep($json), $scrubber->scrubBody($json), $scrubber->filterJsonKeys($json), json_decode((string) $scrubber->scrubDeep((string) json_encode($json)))] as $text) {
                self::assertIsString($text);
                self::assertStringNotContainsString("\0", $text);
                self::assertSame($clean, json_decode($text, true));
            }
            // The JSON text has a parent when it is the value of a key.
            self::assertSame($scrubber->scrubDeep(['error' => ['x' => 1] + $data])['error']['code'] ?? null, json_decode($scrubber->scrubDeep(['error' => json_encode(['x' => 1] + $data)])['error'], true)['code'] ?? null);
            // The end of a cut text has the same rules.
            self::assertDoesNotMatchRegularExpression('/S[12]/', $scrubber->scrubBody(substr($json, 0, -1)));
        }
    }

    public function test_the_parent_rule_reads_a_json_text_one_time(): void
    {
        $scrubber = new Scrubber();
        $row = '{"country":{"code":"MX"},"coupon":{"code":"S1"},"errors":[[{"code":"E1"}]],"n":[1,2,3]},';
        foreach ([$row, '[', '{"country":', ']', '{"a":[', '{}[]'] as $part) {
            self::assertLinear($scrubber->filterJsonKeys(...), '[', $part, 100_000);
        }
    }

    /**
     * Reads a text and a text that is 8 times longer. A linear rule needs about
     * 8 times the time, and a rule with two loops 64 times. A busy computer can
     * stop one run, so the test takes the processor time and tries again.
     *
     * @param  Closure(string): string  $rule
     */
    private static function assertLinear(Closure $rule, string $start, string $part, int $bytes): void
    {
        $ratios = [];
        for ($try = 0; $try < 10; $try++) {
            $times = [];
            foreach ([$bytes, 8 * $bytes] as $size) {
                $text = $start . str_repeat($part, intdiv($size, strlen($part)));
                $before = getrusage();
                $rule($text);
                $after = getrusage();
                self::assertIsArray($before);
                self::assertIsArray($after);
                $times[] = ($after['ru_utime.tv_sec'] - $before['ru_utime.tv_sec']) * 1000 + ($after['ru_utime.tv_usec'] - $before['ru_utime.tv_usec']) / 1000;
            }
            // Very short times are not exact, so the limit has 5 ms more.
            if ($times[1] < 24 * $times[0] + 5) {
                return;
            }
            $ratios[] = round($times[1] / max($times[0], 0.001));
        }
        self::fail($part . ' is not linear. The ratios of the times are ' . implode(', ', $ratios));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function escapedUrls(): iterable
    {
        yield 'escaped one time' => ['see https:\/\/bob:pw@host\/a', 'see https:\/\/bob:[Filtered]@host\/a'];
        yield 'escaped two times' => ['https:\\\\\/\\\\\/bob:pw@host', 'https:\\\\\/\\\\\/bob:[Filtered]@host'];
        yield 'in JSON' => ['{"a":"redis:\/\/:pw@host:6379","b":1}', '{"a":"redis:\/\/:[Filtered]@host:6379","b":1}'];
        yield 'no password' => ['{"a":"https:\/\/host:8080\/x","b":"C:\\\\dir"}', '{"a":"https:\/\/host:8080\/x","b":"C:\\\\dir"}'];
    }

    #[DataProvider('escapedUrls')]
    public function test_the_password_of_a_url_with_escaped_slashes_is_removed(string $text, string $expected): void
    {
        self::assertSame($expected, (new Scrubber())->scrubText($text));
        self::assertSame(['x' => $expected], (new Scrubber())->scrubDeep(['x' => $text]));
    }

    public function test_the_password_of_a_url_in_nested_json_is_removed(): void
    {
        $json = (string) json_encode(['url' => 'https://bob:PRIVATE@host/a']);
        foreach (range(1, 3) as $ignored) {
            foreach ([new Scrubber(), new Scrubber(allowed: ['url', 'token'])] as $scrubber) {
                self::assertStringNotContainsString('PRIVATE', (string) json_encode($scrubber->scrubDeep(['a' => $json])));
                self::assertStringNotContainsString('PRIVATE', $scrubber->scrubBody($json));
            }
            $json = (string) json_encode(['url' => $json]);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function textsWithAUrlAsAValue(): iterable
    {
        $url = 'https://api.example.com/v1?page=2&api_key=PRIVATE1&password=PRIVATE2';
        $json = str_replace('/', '\/', $url);
        yield 'a quoted value' => ["401, message='Unauthorized', url='{$url}'"];
        yield 'a named argument' => ["call(url=\"{$url}\")"];
        yield 'JSON' => ['{"url": "' . $url . '"}'];
        yield 'JSON with escaped slashes' => ['{"url":"' . $json . '"}'];
        yield 'JSON after a text' => ['The server answered {"url":"' . $json . '"}'];
        yield 'JSON in JSON' => ['Body: ' . json_encode(['data' => json_encode(['url' => $url])])];
        yield 'JSON in JSON in JSON' => ['Body: ' . json_encode([json_encode(['data' => json_encode(['url' => $url])])])];
        yield 'no quotes' => ["url={$url} failed"];
        yield 'single quotes and a colon' => ["{'url': '{$url}'}"];
        yield 'a name with no quotes and a colon' => ["url: '{$url}'"];
        yield 'a URL in a URL' => ["url=https://a.example.com/?next={$url}"];
        yield 'an array of PHP' => ["array ( 'url' => '{$url}', )"];
        yield 'a pair in a text' => ["error=\"login failed, password='PRIVATE1' token='PRIVATE2'\""];
        yield 'an array in a text of PHP' => ["'body' => \"array ( 'password' => 'PRIVATE1', 'token' => 'PRIVATE2')\""];
        yield 'a text that is cut' => ["url='{$url}"];
    }

    #[DataProvider('textsWithAUrlAsAValue')]
    public function test_the_rules_also_read_the_value_of_a_usual_key(string $text): void
    {
        $scrubber = new Scrubber();
        foreach ([$scrubber->scrubText($text), $scrubber->scrubDeep(['a' => $text])['a'] ?? null, $scrubber->scrubBody($text)] as $clean) {
            self::assertIsString($clean);
            self::assertStringNotContainsString('PRIVATE', $clean);
            self::assertStringContainsString('[Filtered]', $clean);
        }
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function valuesNextToASecret(): iterable
    {
        // An empty value at the end of another value does not take the next quote.
        yield ['GET failed url="https://h.test/reset?token=" password="hunter2"', 'GET failed url="https://h.test/reset?token=" password="[Filtered]"'];
        yield ['Request: {"url":"https://h.test/?token=","password":"hunter2"}', 'Request: {"url":"https://h.test/?token=","password":"[Filtered]"}'];
        yield ['Request: {"query":"a=1&session=","api_key":"hunter2"}', 'Request: {"query":"a=1&session=","api_key":"[Filtered]"}'];
        yield ["call(url='https://h.test/?token=', secret='hunter2')", "call(url='https://h.test/?token=', secret='[Filtered]')"];
        yield ['url="https://h.test/reset?token=" status="500"', 'url="https://h.test/reset?token=" status="500"'];
        yield ["url='https://h.test/?token=' for 'ana' failed", "url='https://h.test/?token=' for 'ana' failed"];
        // A quote with a backslash, and an end quote with fewer or none.
        yield ['Login failed: password=\"hunter2"', 'Login failed: password=\"[Filtered]"'];
        yield ['password=\"hunter2" token="hunter2"', 'password=\"[Filtered]" token="[Filtered]"'];
        yield ['login password=\"hunter2 failed', 'login password=\"[Filtered] failed'];
        yield ['login password=\"hunter2\" failed', 'login password=\"[Filtered]\" failed'];
        yield ['Bad log: {"body":"{\"x\":\"{\\\\\"password\\\\\":\\\\\"hun","token":"hunter2"}', 'Bad log: {"body":"{\"x\":\"{\\\\\"password\\\\\":\\\\\"[Filtered]","token":"[Filtered]"}'];
    }

    #[DataProvider('valuesNextToASecret')]
    public function test_a_value_ends_at_its_own_quote(string $text, string $expected): void
    {
        $scrubber = new Scrubber();

        self::assertSame($expected, $scrubber->scrubText($text));
        self::assertSame($expected, $scrubber->scrubText($expected), 'The rules do not change their own result.');
    }

    public function test_the_rules_write_the_text_after_a_backslash_one_time(): void
    {
        $text = '{"error":"\"code\": a--password=code==\\\\\"hunter2\\\\\""}';

        self::assertSame(
            ['a' => '{"error":"\"code\": a--password=[Filtered]\\\\\"hunter2\\\\\""}'],
            (new Scrubber())->scrubDeep(['a' => $text]),
        );
    }

    public function test_a_parameter_with_an_open_quote_is_filtered(): void
    {
        $scrubber = new Scrubber();

        self::assertSame('https://h.test/search?q=[Filtered]', $scrubber->scrubUrl('https://h.test/search?q=password%3D%5C%22hunter2'));
        self::assertSame('log=[Filtered]&b=1', $scrubber->scrubBody('log=login+password=\"hunter2&b=1'));
    }

    /**
     * Makes texts with keys, values in values, JSON in JSON, empty values, cuts
     * and backslashes. Each secret has its own number. The scrubber must remove
     * each secret that the rules of version 0.8.0 remove.
     */
    public function test_the_rules_for_a_value_in_a_value_show_no_other_secret(): void
    {
        mt_srand(20261224);
        $scrubber = new Scrubber();
        $pick = static fn(array $list): string => $list[mt_rand(0, count($list) - 1)];
        $number = 0;
        $leaf = static function () use ($pick, &$number): string {
            $around = ['', '', '', '', '"', "'", '\\', '\\\\', '\"', "\\'", ' ', '&', '=', '{', ']', '<', "\n", "\x7F", '=>', '--token ', 'https://h.test/?code=', ', '];

            return mt_rand(0, 4) === 0 ? '' : $pick($around) . 'SECRET' . ++$number . 'E' . $pick($around);
        };
        $make = static function (int $depth) use (&$make, $pick, $leaf): string {
            if ($depth === 0) {
                return $leaf();
            }
            $values = [];
            for ($count = mt_rand(1, 3); $count > 0; $count--) {
                $isSecret = mt_rand(0, 1) === 1;
                $value = $make($isSecret ? 0 : $depth - 1);
                $values[$pick($isSecret ? ['password', 'token', 'api_key', 'DB_PASS', 'code', 'user[password]'] : ['url', 'a', 'data', 'message', 'country', 'user_id'])]
                    = mt_rand(0, 4) === 0 ? substr($value, 0, mt_rand(0, strlen($value))) : $value;
            }
            $form = mt_rand(0, 7);
            if ($form < 3) {
                $json = (string) json_encode($values, JSON_INVALID_UTF8_SUBSTITUTE | ($form === 1 ? JSON_UNESCAPED_SLASHES : 0));

                return $form === 2 ? 'got ' . json_encode($json) : $json;
            }
            $pairs = [];
            foreach ($values as $key => $value) {
                $pairs[] = match ($form) {
                    3 => $key . '="' . addcslashes($value, '"\\') . '"',
                    4 => $key . "='" . $value . "'",
                    5 => "'{$key}' => " . var_export($value, true),
                    6 => $key . '=' . $value,
                    default => $key . '=\"' . $value . $pick(['\"', '"', '']),
                };
            }

            return ($form === 6 ? 'https://h.test/?' : '') . implode($form === 6 ? '&' : $pick([' ', ', ']), $pairs);
        };
        $removed = $more = 0;
        for ($sample = 0; $sample < 8_000; $sample++) {
            $text = $make(mt_rand(1, 3));
            $text = mt_rand(0, 2) === 0 ? substr($text, 0, mt_rand(0, strlen($text))) : $text;
            $reference = ReferenceScrubber::scrubTextAs080($text, $scrubber);
            $clean = $scrubber->scrubText($text);
            preg_match_all('/SECRET\d+E/', $reference, $before);
            preg_match_all('/SECRET\d+E/', $clean, $after);
            $shown = array_diff_key(array_count_values($after[0]), array_count_values($before[0]));
            self::assertSame([], $shown, json_encode([$text, $reference, $clean], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT) ?: '');
            self::assertStringNotContainsString(Scrubber::NOT_SCRUBBED, $clean);
            self::assertStringNotContainsString("\x1C", $clean);
            $removed += preg_match_all('/SECRET\d+E/', $text) - count($after[0]);
            $more += count($before[0]) - count($after[0]);
        }
        self::assertGreaterThan(5_000, $removed);
        self::assertGreaterThan(1_000, $more);
    }

    public function test_the_text_around_a_secret_in_a_value_stays(): void
    {
        $scrubber = new Scrubber();
        self::assertSame("url='https://a.example.com/?page=2&api_key=[Filtered]&sort=asc' failed", $scrubber->scrubText("url='https://a.example.com/?page=2&api_key=x&sort=asc' failed"));
        // The JSON text stays valid.
        $json = json_encode(['data' => json_encode(['url' => 'https://a.example.com/?api_key=x', 'n' => 1])]);
        self::assertSame('x ' . str_replace('api_key=x', 'api_key=[Filtered]', (string) $json), $scrubber->scrubText('x ' . $json));
        // A sensitive key hides its full value.
        self::assertSame('password="[Filtered]" a="b"', $scrubber->scrubText('password="x y=\'z\'" a="b"'));
    }

    public function test_the_rules_for_a_value_in_a_value_are_linear(): void
    {
        $scrubber = new Scrubber();
        foreach (['a=', 'a="', "a='", 'a="b=\'', 'a=\\"', 'a="\\', '"a":"', '\\"a\\":\\"', 'url=https://a/?', "'a' => '", "'a' => \"b' => '", 'password="', 'password=\\"', "'password' => '", "'password' => \"b' => '"] as $part) {
            self::assertLinear($scrubber->scrubText(...), '', $part, 25_000);
        }
    }

    /**
     * The first four are cases of tests/fixtures/scrub/filter-cases.json of the
     * server, and the others are cases of its unit tests.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function webhooks(): iterable
    {
        $workflow = 'https://a.b.environment.api.powerplatform.com:443/workflows/1/triggers/manual/paths/invoke?sv=1.0';
        yield 'a Teams workflow' => ["POST {$workflow}&sig=aB-c_1 (404), stop", "POST {$workflow}&sig=[Filtered] (404), stop"];
        yield 'Google Chat' => ['POST https://chat.googleapis.com/v1/spaces/AAAA/messages?key=K1&token=T-1%3D (404), stop', 'POST https://chat.googleapis.com/v1/spaces/AAAA/messages?key=[Filtered]&token=[Filtered] (404), stop'];
        yield 'JSON text with \u0026' => ['{"url":"' . $workflow . '\u0026sig=aB-c_1","n":1}', '{"url":"' . $workflow . '\u0026sig=[Filtered]","n":1}'];
        yield 'the query of another URL' => ['u=https%3A%2F%2Fchat.googleapis.com%2Fv1%3Fkey%3DK1%26token%3DT-1%253D&b=1', 'u=https%3A%2F%2Fchat.googleapis.com%2Fv1%3Fkey%3D[Filtered]%26token%3D[Filtered]&b=1'];
        yield 'an old workflow' => ['https://prod-1.westus.logic.azure.com/x?sv=1.0\u0026sig=aB-c_1', 'https://prod-1.westus.logic.azure.com/x?sv=1.0\u0026sig=[Filtered]'];
        yield 'JSON text with \u003d' => ['{"u":"https:\/\/chat.googleapis.com\/v1\/spaces\/A\/messages?key\u003dK1\u0026token\u003dT1\u003d","b":1}', '{"u":"https:\/\/chat.googleapis.com\/v1\/spaces\/A\/messages?key\u003d[Filtered]\u0026token\u003d[Filtered]","b":1}'];
        yield 'encoded two times' => ['u=x.logic.azure.us%252Fw%253Fsv%253D1%2526sig%253DaB%25252Bc%2526b%253D1', 'u=x.logic.azure.us%252Fw%253Fsv%253D1%2526sig%253D[Filtered]%2526b%253D1'];
        yield 'no secret' => ['https://chat.googleapis.com/v1/spaces/A/messages is down. See https://a.test/?sort=key', 'https://chat.googleapis.com/v1/spaces/A/messages is down. See https://a.test/?sort=key'];
        yield 'another host' => ['https://a.test/%3Fkey%3DK1 and logic.azure.com.a.test', 'https://a.test/%3Fkey%3DK1 and logic.azure.com.a.test'];
    }

    #[DataProvider('webhooks')]
    public function test_the_secret_parameter_of_a_webhook_is_removed(string $text, string $expected): void
    {
        $scrubber = new Scrubber();

        self::assertSame($expected, $scrubber->scrubText($text));
        self::assertSame($expected, $scrubber->scrubText($expected));
        self::assertSame($expected, $scrubber->forUser()->scrubText($text));
    }

    public function test_the_secret_of_a_webhook_never_stays_in_any_form(): void
    {
        // The parts keep a check for secrets in the source from a false alarm.
        $sig = 'AbC-dEf' . '_123ghiJKL456mnoPQR789stuVWX0yzABC';
        $token = 'tOkEnAbC' . 'dEf_123-ghiJKL456mnoPQR789stu';
        $workflow = 'triggers/manual/paths/invoke?api-version=1&sp=%2Ftriggers%2Fmanual%2Frun&sv=1.0';
        $scrubber = new Scrubber();
        foreach ([
            "https://default0a1b.c2.environment.api.powerplatform.com:443/workflows/0a1b/{$workflow}&sig={$sig}",
            "https://prod-12.westus.logic.azure.com:443/workflows/0a1b/{$workflow}&sig={$sig}",
            "https://chat.googleapis.com/v1/spaces/AAAAbCdEfGh/messages?key={$sig}&token={$token}%3D",
        ] as $url) {
            foreach ([$url, str_replace('&', '\u0026', $url), str_replace('&', '&amp;', $url), str_replace('/', '\/', $url), rawurlencode($url), rawurlencode(rawurlencode($url))] as $form) {
                $results = [$scrubber->scrubUrl($form), $scrubber->scrubBody("text={$form}"), $scrubber->scrubDeep(['hook' => $form])];
                foreach (["POST {$form} failed (400), stop", '{"url":"' . $form . '"}', "Get \"{$form}\": dial tcp", "https://proxy.test/?u={$form}"] as $text) {
                    array_push($results, $scrubber->scrubText($text), $scrubber->scrubUrl($text), $scrubber->scrubDeep($text), $scrubber->scrubStart($text . str_repeat(' more', 1000), 300));
                }
                $all = (string) json_encode($results);
                self::assertStringNotContainsString($sig, $all, $form);
                self::assertStringNotContainsString($token, $all, $form);
            }
        }
    }

    public function test_the_rule_for_webhooks_is_linear(): void
    {
        $scrubber = new Scrubber();
        foreach (['chat.googleapis.com', '.logic.azure.com?sig=', 'chat.googleapis.com ', '&key=', '&key=%25', '%25', '%2525', '&key=a', 'a', '\\u003d', '\\/', '.api.', '.api.gov.powerplatform.'] as $part) {
            foreach (['', 'chat.googleapis.com?key='] as $start) {
                self::assertLinear($scrubber->scrubText(...), $start, $part, 25_000);
            }
        }
        // PCRE does not stop at one of its limits.
        self::assertSame('chat.googleapis.com?key=[Filtered]', $scrubber->scrubText('chat.googleapis.com?key=' . str_repeat('a%2B', 50_000)));
    }

    public function test_the_rule_for_escaped_urls_is_linear(): void
    {
        $scrubber = new Scrubber();
        foreach (['https:\/\/', 'a:\/\/b:', 'https:\/\/bob:pw@host ', ':' . str_repeat('\\', 400), '\\', 'a'] as $part) {
            self::assertLinear($scrubber->scrubText(...), 'x:\/\/b', $part, 125_000);
        }
    }

    public function test_the_app_can_allow_a_key(): void
    {
        $scrubber = new Scrubber(allowed: ['code', 'Session-ID', 'auth_token', 'Authorization']);

        foreach (['code', 'CODE', 'session_id', 'sessionId', 'authToken', 'auth-token'] as $key) {
            self::assertFalse($scrubber->isSensitive($key), $key);
        }
        // It is an exact name, not a part of a name.
        foreach (['session', 'my_auth_token', 'user[code]', 'access_code'] as $key) {
            self::assertTrue($scrubber->isSensitive($key), $key);
        }
        self::assertSame(['session' => '[Filtered]', 'code' => 'MX'], $scrubber->scrubDeep(['session' => ['code' => 'x'], 'code' => 'MX']));
        self::assertSame('code=MX&token=[Filtered]', $scrubber->scrubQueryString('code=MX&token=x'));
        self::assertSame('{"code": "MX", "token": "[Filtered]"}', $scrubber->scrubDeep('{"code": "MX", "token": "x"}'));
        self::assertSame("['auth_token' => 'x1', 'token' => '[Filtered]']", $scrubber->scrubText("['auth_token' => 'x1', 'token' => 'x']"));
        self::assertSame('auth_token: 0a1b2c3d4e5f6a7b8c', $scrubber->scrubText('auth_token: 0a1b2c3d4e5f6a7b8c'));
        self::assertSame('run --auth-token x --token [Filtered]', $scrubber->scrubText('run --auth-token x --token x'));
    }

    public function test_an_allowed_key_keeps_the_rules_for_the_values(): void
    {
        $scrubber = new Scrubber(allowed: ['token']);
        $values = [
            '4111 1111 1111 1111', 'Bearer abc.DEF-123_xyz', 'ghp_' . str_repeat('a1B2', 9),
            "-----BEGIN PRIVATE KEY-----\nMIIEpAIBAAKCAQEA0a1b\n-----END PRIVATE KEY-----",
        ];
        foreach ($values as $value) {
            self::assertStringContainsString('[Filtered]', $scrubber->scrubDeep(['token' => $value])['token']);
        }
        self::assertSame(['token' => 'redis://app:[Filtered]@cache'], $scrubber->scrubDeep(['token' => 'redis://app:s3cret@cache']));
        self::assertSame(['token' => ['password' => '[Filtered]']], $scrubber->scrubDeep(['token' => ['password' => 'x']]));
    }

    public function test_scrub_fields_wins_over_scrub_allow(): void
    {
        self::assertTrue((new Scrubber(['tenant', 'code'], ['tenant', 'code', 'token']))->isSensitive('tenant'));
        self::assertTrue((new Scrubber(['code'], ['code']))->isSensitive('code'));
    }

    #[DataProvider('keys')]
    public function test_it_finds_the_sensitive_keys_of_the_server_rules(string $key, bool $sensitive): void
    {
        self::assertSame($sensitive, (new Scrubber())->isSensitive($key));
    }

    public function test_it_filters_values_at_all_depths(): void
    {
        $out = (new Scrubber())->scrubDeep([
            'user' => ['name' => 'Ana', 'password' => 'hunter2', 'tokens' => ['a', 'b']],
            'list' => [['api_key' => 'x']],
        ]);

        self::assertSame([
            'user' => ['name' => 'Ana', 'password' => '[Filtered]', 'tokens' => '[Filtered]'],
            'list' => [['api_key' => '[Filtered]']],
        ], $out);
    }

    public function test_it_keeps_a_time_in_milliseconds_microseconds_or_nanoseconds(): void
    {
        $scrubber = new Scrubber();
        for ($i = 0; $i < 200; $i++) {
            foreach (['', '000', '000000'] as $unit) {
                $text = 'at ' . (1766551234000 + $i * 977) . $unit;
                self::assertSame($text, $scrubber->scrubText($text));
            }
        }
    }

    public function test_a_date_with_a_time_is_not_a_card_number(): void
    {
        // The digits of these texts pass the check of a card number.
        foreach (['2026-12-24 102030457', '202612241020302', 'export-2026-12-24 1020302.csv'] as $text) {
            self::assertSame($text, (new Scrubber())->scrubText($text));
        }
        // Cards also start with 22.
        self::assertSame('card [Filtered]', (new Scrubber())->scrubText('card 2223 0000 4840 0011'));
    }

    public function test_it_filters_card_numbers_that_pass_luhn(): void
    {
        $scrubber = new Scrubber();

        self::assertSame('card [Filtered] end', $scrubber->scrubDeep('card 4111 1111 1111 1111 end'));
        self::assertSame('id 1234567890123 end', $scrubber->scrubDeep('id 1234567890123 end'));
    }

    public function test_it_filters_query_parameters_of_a_url(): void
    {
        self::assertSame(
            'https://api.example.com/me?access_token=[Filtered]&page=2#top',
            (new Scrubber())->scrubUrl('https://api.example.com/me?access_token=abc&page=2#top'),
        );
    }

    public function test_extra_words_of_the_app_apply(): void
    {
        $scrubber = new Scrubber(['Tenant-Code']);

        self::assertSame(['tenant_code' => '[Filtered]'], $scrubber->scrubDeep(['tenant_code' => 'x']));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function texts(): iterable
    {
        yield 'email' => ["Duplicate entry 'bob@example.com' for key", "Duplicate entry '[Filtered]' for key"];
        yield 'bearer token' => ['sent Authorization: Bearer abc.DEF-123_xyz', 'sent Authorization: Bearer [Filtered]'];
        yield 'bearer prose' => ['Bearer authentication failed', 'Bearer authentication failed'];
        yield 'jwt' => ['token eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.c2lnbmF0dXJl end', 'token [Filtered] end'];
        yield 'server key' => ['key mts_0123456789abcdef0123456789abcdef used', 'key [Filtered] used'];
        yield 'browser key' => ['key mtp_0123456789abcdef0123456789abcdef used', 'key [Filtered] used'];
        yield 'server key from before the rename' => ['key rbs_0123456789abcdef0123456789abcdef used', 'key [Filtered] used'];
        yield 'browser key from before the rename' => ['key rbp_0123456789abcdef0123456789abcdef used', 'key [Filtered] used'];
        yield 'bcrypt hash' => ['values ($2y$10$abcdefghijklmnopqrstuv)', 'values ([Filtered])'];
        yield 'argon hash' => ['h=$argon2id$v=19$m=65536,t=4,p=1$c2FsdA$aGFzaA end', 'h=[Filtered] end'];
        yield 'key value' => ['connect failed: host=db password=hunter2 port=5432', 'connect failed: host=db password=[Filtered] port=5432'];
        yield 'quoted key value' => ["where password = 'hunter2' limit 1", "where password = '[Filtered]' limit 1"];
        yield 'json pair' => ['{"api_key": "abc", "name": "Ana"}', '{"api_key": "[Filtered]", "name": "Ana"}'];
        yield 'url user info' => ['redis://app:s3cret@cache.internal:6379 refused', 'redis://app:[Filtered]@cache.internal:6379 refused'];
        yield 'card' => ['card 4111 1111 1111 1111 end', 'card [Filtered] end'];
        yield 'command option' => ['mysqldump --user=app --password=hunter2 shop', 'mysqldump --user=app --password=[Filtered] shop'];
        yield 'command option with a key and a value' => ["x --token pwd = 'hunter2'", "x --token [Filtered] = '[Filtered]'"];
        // The parts of each token are separate here, so a scanner of secrets does not stop a push.
        yield 'aws key id' => ['key ' . 'AKIA' . 'IOSFODNN7EXAMPLE' . ' refused', 'key [Filtered] refused'];
        yield 'stripe key' => ['Invalid API Key provided: ' . 'sk_' . 'live_' . 'a1B2c3D4e5F6g7H8', 'Invalid API Key provided: [Filtered]'];
        yield 'stripe webhook secret' => ['no match for ' . 'whsec_' . 'a1B2c3D4e5F6g7H8', 'no match for [Filtered]'];
        yield 'github token' => ['clone with ' . 'ghp_' . str_repeat('a1B2', 9) . ' failed', 'clone with [Filtered] failed'];
        yield 'github fine-grained token' => ['github_' . 'pat_' . str_repeat('a1B2_', 9) . ' failed', '[Filtered] failed'];
        yield 'slack token' => ['post with ' . 'xoxb-' . '123456789012-abcDEF123' . ' failed', 'post with [Filtered] failed'];
        yield 'openai key' => ['Incorrect API key provided: ' . 'sk-' . 'proj-' . str_repeat('a1-B_', 5) . '.', 'Incorrect API key provided: [Filtered].'];
        yield 'google key' => ['GET with ' . 'AIza' . str_repeat('a1-B_', 7) . ' failed', 'GET with [Filtered] failed'];
        yield 'basic credentials' => ['sent Authorization: Basic ' . base64_encode('ana:hunter2'), 'sent Authorization: Basic [Filtered]'];
        yield 'laravel key' => ['APP_KEY ' . 'base64:' . base64_encode(str_repeat('k', 32)) . ' is old', 'APP_KEY [Filtered] is old'];
        yield 'private key' => ["cannot read -----BEGIN RSA PRIVATE KEY-----\nMIIEpAIBAAKCAQEA0a1b\nc3d4==\n-----END RSA PRIVATE KEY----- in a.pem", 'cannot read [Filtered] in a.pem'];
        yield 'private key that is cut' => ["cannot read -----BEGIN PRIVATE KEY-----\nMIIEpAIBAAKCAQEA0a1b\nc3d4", 'cannot read [Filtered]'];
        yield 'private key in json' => ['cannot read -----BEGIN PRIVATE KEY-----\nMIIEpAIBAAKCAQEA0a1b\n-----END PRIVATE KEY-----\n.', 'cannot read [Filtered]\n.'];
        yield 'password with a colon' => ['login with password: hunter2 failed', 'login with password: [Filtered] failed'];
        yield 'token with a colon' => ['X-Token: 0a1b2c3d4e5f6a7b8c', 'X-Token: [Filtered]'];
        yield 'php array' => ["['user' => 'ana', 'password' => 'hunter2']", "['user' => 'ana', 'password' => '[Filtered]']"];
        yield 'php array that starts as a rule' => ["['password' => 'required1']", "['password' => '[Filtered]']"];
        yield 'xml element' => ['<user>ana</user><ns:password type="t">hunter2</ns:password>', '<user>ana</user><ns:password type="t">[Filtered]</ns:password>'];
        yield 'email in a query' => ['GET /me?to=ana%40example.com&page=2 failed', 'GET /me?to=[Filtered]&page=2 failed'];
        yield 'plain text' => ['Order 42 failed at step 3: timeout', 'Order 42 failed at step 3: timeout'];
    }

    #[DataProvider('texts')]
    public function test_it_filters_secret_values_in_free_text(string $text, string $expected): void
    {
        self::assertSame($expected, (new Scrubber())->scrubText($text));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function normalTexts(): iterable
    {
        yield ['Basic authentication is required'];
        yield ['Basic plan: 20 seats'];
        yield ['The password: please enter a new one'];
        yield ['Invalid password: too short'];
        yield ['Unexpected token: name42 on line 7'];
        yield ['secret: maximum 100 characters'];
        yield ['The task-0123456789abcdef0123456789abcdef0123 failed'];
        yield ['Order sk-1042 is late'];
        yield ['risk_live_update and task_test_example123 ran'];
        yield ['ASIAN MARKETS and AKIANE'];
        yield ['Order 01JFW8Z6Q2M7V3K9T5R1X0Y4B8 not found'];
        yield ['uuid 550e8400-e29b-41d4-a716-446655440000'];
        yield ['sha 76c62c9f0a1b2c3d4e5f60718293a4b5c6d7e8f9'];
        yield ['The text -----BEGIN PRIVATE KEY----- is not in the file key.pem'];
        yield ['data:image/png;base64:abcd'];
        yield ["['code' => 'E1', 'key' => 'id', 'session' => 'redis', 'auth' => 'basic']"];
        yield ['<code>E1</code><key>id</key><td>secret</td>'];
        yield ['width=50%40 discount'];
        yield ['App\\Http\\Controllers\\PasswordController::store: line 42'];
        yield ['Column password: varchar(255)'];
        yield ["['password' => 'required', 'new_password' => 'required|string|min:8|confirmed', 'token' => 'nullable']"];
        yield ["['password' => 'hashed', 'secret' => 'encrypted']"];
        yield ["['password' => 'required_with:email|between:8,64']"];
        yield ['Call to undefined method App\\Models\\User::tokens2()'];
    }

    #[DataProvider('normalTexts')]
    public function test_it_keeps_normal_words_and_ids(string $text): void
    {
        self::assertSame($text, (new Scrubber())->scrubText($text));
    }

    public function test_the_new_patterns_read_a_long_text_one_time(): void
    {
        $scrubber = new Scrubber();
        $started = hrtime(true);
        foreach (['-----BEGIN PRIVATE KEY----- ', 'a%40', 'password: a', "'password' => '", '<password>', 'basic YW5h ', 'sk-', 'password:' . str_repeat('a', 50)] as $piece) {
            $scrubber->scrubText(str_repeat($piece, intdiv(200_000, strlen($piece))));
        }
        self::assertLessThan(3.0, (hrtime(true) - $started) / 1e9);
    }

    public function test_it_filters_token_like_path_parts_and_the_query_of_a_url(): void
    {
        $scrubber = new Scrubber();

        self::assertSame(
            'https://app.test/reset/[Filtered]?email=[Filtered]&page=2',
            $scrubber->scrubUrl('https://app.test/reset/' . str_repeat('ab12', 16) . '?email=bob%40example.com&page=2'),
        );
        self::assertSame(
            'https://app.test/orders/550e8400-e29b-41d4-a716-446655440000/items/42',
            $scrubber->scrubUrl('https://app.test/orders/550e8400-e29b-41d4-a716-446655440000/items/42'),
        );
        self::assertSame(
            'https://app.test/blog/my-very-long-blog-post-title-for-2024',
            $scrubber->scrubUrl('https://app.test/blog/my-very-long-blog-post-title-for-2024'),
        );
        self::assertSame('https://app:[Filtered]@app.test/', $scrubber->scrubUrl('https://app:pw@app.test/'));
    }

    public function test_a_json_body_that_does_not_parse_has_its_sensitive_keys_filtered(): void
    {
        // The same case as the server test of the same name.
        $body = '{"user": "ana", "password" : "hun\\"ter2", "auth": {"token": "t1", "n": [1, "}"]}, "api_key": 42, "card": "4111111111111111", "client_secret": "s3cr';

        self::assertSame(
            '{"user": "ana", "password" : "[Filtered]", "auth": "[Filtered]", "api_key": "[Filtered]", "card": "[Filtered]", "client_secret": "[Filtered]"',
            (new Scrubber())->scrubBody($body),
        );
    }

    public function test_a_body_of_pairs_is_scrubbed_as_a_query(): void
    {
        self::assertSame('email=[Filtered]&password=[Filtered]', (new Scrubber())->scrubBody('email=a%40b.co&password=x'));
    }

    /**
     * The faster patterns must find each secret that the patterns of version
     * 0.4.0 found. The samples join pieces that the patterns look for. A later
     * version can only filter more, for example in the value of a usual key.
     */
    public function test_the_text_rules_find_each_secret_that_version_0_4_0_found(): void
    {
        mt_srand(20261223);
        $pieces = [
            'a', 'B', '7', '_', '-', '.', '%', '+', '@', '@', ':', '=', '=', '/', '\\', '"', "'", '&', ',', ';', ' ', "\n", '[', ']', '{', '}', '$',
            'password', 'pwd', 'token', 'code', 'sid', 'x_api_key', 'user', 'é', "\xff", '://', 'https://u:pw@h.mx/', 'postgres://', 'bearer ', 'Bearer ', 'abcdef12345',
            'ana@example.com', 'b.c+d@x-y.co.uk', '@example.com', '.com', 'mts_0123456789abcdef0123456789abcdef', 'rbp_', '0123456789abcdef',
            'eyJhbGci.eyJzdWIi.sig-_1', 'eyJ', '$2y$10$', 'abcdefghijklmnopqrstuv', '$argon2id$v=19$m=1,t=2$abc', '4242 4242 4242 4242', '4111-1111-1111-1111', '1234567890123',
            '"password": "se\"cret"', "secret = 'x'", 'token=abc', '"pin":',
        ];
        $last = count($pieces) - 1;
        $scrubber = new Scrubber();
        $changed = $same = 0;
        for ($sample = 0; $sample < 20_000; $sample++) {
            $text = '';
            for ($length = mt_rand(1, 14); $length > 0; $length--) {
                $text .= $pieces[mt_rand(0, $last)];
            }
            if (str_contains($text, '--') || preg_match('/(?:password|pwd|token|key):/', $text) === 1) {
                // Version 0.4.0 had no rule for command options and for "password: value".
                continue;
            }
            $expected = ReferenceScrubber::scrubText($text, $scrubber);
            $changed += $expected === $text ? 0 : 1;
            $clean = $scrubber->scrubText($text);
            if ($clean === $expected) {
                $same += $expected === $text ? 0 : 1;

                continue;
            }
            if (preg_match('/=[^\s=]+4242 |=\s*\\\\+["\']/', $text) === 1) {
                // The value of the key ends in the middle of the card number, or
                // version 0.4.0 had no rule for a quote with a backslash.
                continue;
            }
            // The backslash before a quote now stays.
            $kept = implode('.*', array_map(static fn(string $part): string => preg_quote($part, '~'), explode('[Filtered]', str_replace('\\', '', $clean))));
            self::assertMatchesRegularExpression('~^' . $kept . '$~sD', str_replace('\\', '', $expected), 'The text is ' . json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE));
        }
        self::assertGreaterThan(5_000, $changed);
        self::assertGreaterThan(0.9 * $changed, $same);
    }

    public function test_a_text_that_pcre_cannot_read_becomes_a_marker(): void
    {
        $old = [(string) ini_get('pcre.backtrack_limit'), (string) ini_get('pcre.jit')];
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '5');
        try {
            $scrubber = new Scrubber();
            foreach ([
                'the login has password="hunter2 hunter2 hunter2"',
                'write to someone.with.a.long.name@mail.example.com',
                'card 4242 4242 4242 4242 of the user',
            ] as $text) {
                $result = $scrubber->scrubText($text);
                self::assertStringNotContainsString('hunter2', $result);
                self::assertStringNotContainsString('someone', $result);
                self::assertStringNotContainsString('4242', $result);
                self::assertStringContainsString('[Filtered', $result);
            }
        } finally {
            ini_set('pcre.backtrack_limit', $old[0]);
            ini_set('pcre.jit', $old[1]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function jsonColumn(): array
    {
        return [
            'theme' => 'dark',
            'credentials' => ['user' => 'S3CRET-A', 'list' => ['S3CRET-B']],
            'api_tokens' => ['S3CRET-C'],
            'pin' => 987654,
            'more' => json_encode(['size' => 5, 'token' => 'S3CRET-D"\\', 'inside' => json_encode(['pin' => 987654, 'session' => ['S3CRET-E'], 'é/' => 1])]),
            'list' => [json_encode(['cvv' => 987])],
        ];
    }

    public function test_a_text_with_json_gets_the_key_rules(): void
    {
        $column = self::jsonColumn();
        $clean = (new Scrubber())->scrubDeep($column);
        self::assertIsArray($clean);
        foreach ([0, JSON_PRETTY_PRINT, JSON_HEX_QUOT, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE] as $flags) {
            $json = (string) json_encode($column, $flags);
            foreach ([$json, " \n" . $json] as $text) {
                $out = (new Scrubber())->scrubDeep(['settings' => $text])['settings'];
                self::assertStringNotContainsString('S3CRET', $out);
                self::assertStringNotContainsString('987', $out);
                self::assertSame($clean, json_decode($out, true));
            }
            // The app encoded the text two times.
            $out = (new Scrubber())->scrubDeep((string) json_encode($json));
            self::assertSame($clean, json_decode(json_decode($out), true));
        }
    }

    public function test_json_that_is_cut_at_any_character_leaks_nothing(): void
    {
        $scrubber = new Scrubber();
        foreach ([0, JSON_PRETTY_PRINT, JSON_HEX_QUOT] as $flags) {
            $json = (string) json_encode(self::jsonColumn(), $flags);
            foreach ([$json, (string) json_encode($json, $flags)] as $text) {
                for ($length = 1; $length <= strlen($text); $length++) {
                    foreach (['', '...'] as $end) {
                        $out = $scrubber->scrubDeep(substr($text, 0, $length) . $end);
                        self::assertDoesNotMatchRegularExpression('~S3C|98~', $out, substr($text, 0, $length));
                    }
                }
            }
        }
    }

    public function test_json_with_no_secret_and_text_that_looks_like_json_stay(): void
    {
        $texts = [
            '{"size": 5, "tags": ["a\\"b", "c\\/d"], "inside": "{\\"size\\": 5}"}',
            '[2026-12-23 10:00:00] local.ERROR: no file "a.txt"',
            '[]', '{', '"', '"\\', '{"a', '["\\ud83d', '" quoted "',
        ];

        self::assertSame($texts, (new Scrubber())->scrubDeep($texts));
    }

    public function test_a_rule_of_a_form_is_no_secret_only_with_an_arrow(): void
    {
        $scrubber = new Scrubber();

        self::assertSame("'password' => 'required|min:8'", $scrubber->scrubText("'password' => 'required|min:8'"));
        self::assertSame('<password>[Filtered]</password>', $scrubber->scrubText('<password>required</password>'));
        self::assertSame("'password' => '[Filtered]'", $scrubber->scrubText("'password' => 'required|hunter2'"));
    }

    public function test_json_text_in_many_levels_does_not_become_much_longer(): void
    {
        $limit = (string) ini_get('memory_limit');
        $scrubber = new Scrubber();
        foreach (['password=PRIVATE1', '{"password":"PRIVATE1"}', '{"url":"https://a.example.com/?token=PRIVATE1","password":"PRIVATE1"}'] as $text) {
            // With the usual \\, 24 levels are 33 MB.
            for ($level = 0; $level < 24; $level++) {
                $text = '["' . str_replace(['\\', '"'], ['\u005c', '\u0022'], $text) . '"]';
            }
            ini_set('memory_limit', (string) (memory_get_usage(true) + 16 * 1024 * 1024));
            try {
                $results = [$scrubber->scrubBody($text), $scrubber->scrubDeep(['a' => $text])['a'], $scrubber->scrubStart($text, 8_192), $scrubber->scrubText($text)];
            } finally {
                ini_set('memory_limit', $limit);
            }
            foreach ($results as $index => $clean) {
                self::assertIsString($clean);
                self::assertLessThan(4 * strlen($text), strlen($clean));
                if ($index < 3) {
                    self::assertStringNotContainsString('PRIVATE1', $clean);
                    self::assertStringContainsString('[Filtered]', $clean);
                }
            }
        }
        // The usual form of JSON text in a few levels stays.
        $text = (string) json_encode(['a' => json_encode(['b' => json_encode(['c' => json_encode(['pin' => 1, 'd' => 'x'])])])]);
        self::assertStringContainsString('\"d\\', $scrubber->scrubBody($text));
        self::assertStringNotContainsString(':1', $scrubber->scrubBody($text));
    }

    public function test_hostile_json_text_costs_little_time(): void
    {
        $nested = 'x';
        while (strlen($nested) < 100_000) {
            $nested = (string) json_encode(['a' => $nested, 'token' => 1]);
        }
        $texts = [
            $nested,
            '[' . str_repeat('"', 100_000),
            '[' . str_repeat('"\\"', 33_000),
            '["' . str_repeat('\\', 100_001),
            '["' . str_repeat('\\"{', 33_000),
            '{"token":' . str_repeat('[', 100_000),
            str_repeat('{"token":', 11_000),
            str_repeat('["\\"token\\":', 7_000),
        ];
        $scrubber = new Scrubber();
        foreach ($texts as $text) {
            $start = hrtime(true);
            $scrubber->filterJsonKeys($text);
            self::assertLessThan(0.5, (hrtime(true) - $start) / 1e9, substr($text, 0, 20));
        }
    }
}
