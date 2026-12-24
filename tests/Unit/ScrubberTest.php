<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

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
        yield 'plain text' => ['Order 42 failed at step 3: timeout', 'Order 42 failed at step 3: timeout'];
    }

    #[DataProvider('texts')]
    public function test_it_filters_secret_values_in_free_text(string $text, string $expected): void
    {
        self::assertSame($expected, (new Scrubber())->scrubText($text));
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
     * 0.4.0 found. The samples join pieces that the patterns look for.
     */
    public function test_the_text_rules_give_the_same_text_as_version_0_4_0(): void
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
        $changed = 0;
        for ($sample = 0; $sample < 20_000; $sample++) {
            $text = '';
            for ($length = mt_rand(1, 14); $length > 0; $length--) {
                $text .= $pieces[mt_rand(0, $last)];
            }
            if (str_contains($text, '--')) {
                // Version 0.4.0 had no rule for command options.
                continue;
            }
            $expected = ReferenceScrubber::scrubText($text, $scrubber);
            $changed += $expected === $text ? 0 : 1;
            if ($scrubber->scrubText($text) !== $expected) {
                self::assertSame($expected, $scrubber->scrubText($text), 'The text is ' . json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE));
            }
        }
        self::assertGreaterThan(5_000, $changed);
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
