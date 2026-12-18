<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\Scrubber;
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
        $out = (new Scrubber())->scrub([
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

        self::assertSame('card [Filtered] end', $scrubber->scrub('card 4111 1111 1111 1111 end'));
        self::assertSame('id 1234567890123 end', $scrubber->scrub('id 1234567890123 end'));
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

        self::assertSame(['tenant_code' => '[Filtered]'], $scrubber->scrub(['tenant_code' => 'x']));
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
}
