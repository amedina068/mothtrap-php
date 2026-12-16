<?php

declare(strict_types=1);

namespace Rustybar\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rustybar\Scrubber;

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
}
