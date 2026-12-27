<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\Scrubber;
use Mothtrap\UserFields;
use PHPUnit\Framework\TestCase;

/**
 * Fixtures/keys.json has the same keys in the tests of each Mothtrap SDK.
 */
final class KeyTableTest extends TestCase
{
    /**
     * @return list<string>
     */
    private static function keys(string $group): array
    {
        $table = json_decode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/keys.json'), true);
        self::assertIsArray($table);
        self::assertIsArray($table[$group]);
        self::assertNotSame([], $table[$group]);

        return array_values(array_filter($table[$group], is_string(...)));
    }

    public function test_the_scrubber_filters_the_keys_with_a_secret(): void
    {
        $scrubber = new Scrubber();
        $sent = array_filter(self::keys('filtered'), static fn(string $key): bool => ! $scrubber->isSensitive($key));

        self::assertSame([], array_values($sent));
    }

    public function test_the_scrubber_keeps_the_usual_keys(): void
    {
        $scrubber = new Scrubber();

        self::assertSame([], array_values(array_filter(self::keys('sent'), $scrubber->isSensitive(...))));
    }

    public function test_a_usual_word_next_to_a_secret_word_does_not_hide_it(): void
    {
        $scrubber = new Scrubber();
        $sent = [];
        foreach (['author', 'authors', 'authored', 'authoring', 'authority', 'authorship'] as $usual) {
            foreach ([...Scrubber::DEFAULT_WORDS, ...Scrubber::SDK_WORDS, ...Scrubber::PART_WORDS, ...Scrubber::EDGE_WORDS, ...Scrubber::LAST_PART_WORDS] as $secret) {
                foreach (['', '_', '-', '.'] as $separator) {
                    $keys = [$usual . $separator . $secret, $usual . $separator . $secret . '2', strtoupper($usual) . $separator . $secret, $usual . $separator . ucfirst($secret), $secret . $separator . $usual];
                    array_push($sent, ...array_filter($keys, static fn(string $key): bool => ! $scrubber->isSensitive($key)));
                }
            }
        }

        self::assertSame([], $sent);
    }

    public function test_the_fields_of_a_person_go_out_when_the_app_gives_them(): void
    {
        $fields = new UserFields((new Scrubber())->forUser());
        foreach (['user_name_option', 'user_email_option', 'user_ip_option', 'user_contact_filtered', 'user_stays'] as $group) {
            $given = array_fill_keys(self::keys($group), 'x');
            [$user] = $fields->read($given);
            $data = is_array($user['data'] ?? null) ? $user['data'] : [];
            unset($user['data']);

            self::assertEquals($given, $user + $data, $group);
        }
    }

    public function test_the_keys_with_a_secret_are_filtered_in_the_user(): void
    {
        $given = array_fill_keys(self::keys('filtered'), 'x');
        [$user] = (new UserFields((new Scrubber())->forUser()))->read(['data' => ['deep' => $given]] + $given);

        // The table has more keys than an event keeps.
        self::assertIsArray($user['data'] ?? null);
        $sent = [];
        array_walk_recursive($user['data'], static function (mixed $value, int|string $key) use (&$sent): void {
            if ($value !== Scrubber::FILTERED && $key !== '...') {
                $sent[] = $key;
            }
        });
        self::assertSame([], $sent);
    }
}
