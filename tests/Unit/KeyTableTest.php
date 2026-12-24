<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\Options;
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

    /**
     * The fields that stay, with their values.
     *
     * @param  array<string, mixed>  $options
     * @return array<mixed>
     */
    private static function moved(string $group, array $options = []): array
    {
        return (new UserFields(new Options($options), new Scrubber()))->filterMoved(array_fill_keys(self::keys($group), 'x'));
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

    public function test_the_words_of_a_person_obey_their_options(): void
    {
        foreach (['user_name_option' => 'send_user_name', 'user_email_option' => 'send_user_email', 'user_ip_option' => 'send_user_ip'] as $group => $option) {
            self::assertSame([], self::moved($group), $option);
            self::assertSame(self::keys($group), array_keys(self::moved($group, [$option => true])), $option);
        }
    }

    public function test_the_contact_data_is_filtered_and_the_other_fields_stay(): void
    {
        self::assertSame(array_fill_keys(self::keys('user_contact_filtered'), Scrubber::FILTERED), self::moved('user_contact_filtered'));
        self::assertSame(array_fill_keys(self::keys('user_stays'), 'x'), self::moved('user_stays'));
        $facts = array_fill_keys(['email_verified_at', 'email_count', 'phone_verified', 'address_id', 'nombre_id', 'zip_code', 'shipping'], 'x');
        self::assertSame($facts, (new UserFields(new Options(), new Scrubber()))->filterMoved($facts));
        self::assertSame(['teléfono' => Scrubber::FILTERED, 'direcciónFiscal' => Scrubber::FILTERED], (new UserFields(new Options(), new Scrubber()))->filterMoved(['teléfono' => 'x', 'direcciónFiscal' => 'x']));
    }
}
