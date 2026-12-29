<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\Client;
use Mothtrap\FoundUser;
use Mothtrap\ModelKeys;
use Mothtrap\Options;
use Mothtrap\Scope;
use Mothtrap\Scrubber;
use Mothtrap\Serializer;
use Mothtrap\Tests\Fixtures\AppObject;
use Mothtrap\Tests\Fixtures\Customer;
use Mothtrap\Tests\Fixtures\Order;
use Mothtrap\Tests\Fixtures\Plan;
use Mothtrap\Tests\Fixtures\UserId;
use Mothtrap\Tests\Support\Schema;
use Mothtrap\Transport\MemoryTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * The app decides which fields of its user go out. When the SDK itself finds
 * the user, only the id goes out, and each option adds its field.
 */
final class UserTest extends TestCase
{
    private const EMAIL = 'ana@example.com';

    private MemoryTransport $transport;

    /**
     * @param  array<string, mixed>  $options
     */
    private function client(array $options = []): Client
    {
        $this->transport = new MemoryTransport();

        return new Client(new Options($options + ['transport' => $this->transport, 'release' => null, 'mode' => 'request']));
    }

    /**
     * The user of a new event. Null when the event has no user.
     *
     * @param  array<string, mixed>  $fields
     * @return array<mixed>|null
     */
    private function userOf(Client $client, array $fields = []): ?array
    {
        self::assertNotNull($client->captureMessage('x', fields: $fields));
        $client->flush();
        $events = $this->transport->events();
        $event = $events[count($events) - 1];
        Schema::assertValidEvent($event);
        $event = json_decode((string) json_encode($event), true);
        self::assertIsArray($event);
        if (! array_key_exists('user', $event)) {
            return null;
        }
        self::assertIsArray($event['user']);

        return $event['user'];
    }

    public function test_each_field_that_the_app_gives_goes_out_with_the_default_options(): void
    {
        $own = [
            'plan' => 'pro', 'phone' => '+52 55 1234 5678', 'mobile' => '5215512345678', 'first_name' => 'Ana', 'last_login_ip' => '203.0.113.9', 'birthday' => '1990-05-01',
            'address' => ['street' => 'Av. Juárez 5', 'postal_code' => '06050'], 'contacts' => [['name' => 'Luis', 'email' => 'luis@example.com']],
            'note' => 'Write to luis@example.com', 'work_email' => 'ana%40example.com', 'age' => 34, 'active' => true,
        ];
        $known = ['email' => self::EMAIL, 'username' => 'ana1', 'name' => 'Ana Ruiz', 'ip_address' => '203.0.113.9'];
        $client = $this->client();
        $client->getScope()->setUser(['id' => 42] + $known + $own + ['nothing' => null]);

        // The depth of user.data is 3, so the contacts keep their limit.
        $expected = ['id' => '42'] + $known + ['data' => ['contacts' => [['name' => 'Luis', 'email' => 'luis@example.com']]] + $own];
        self::assertEquals($expected, $this->userOf($client));

        // The same fields in the data that the app writes itself, and in the fields of one event.
        $client->getScope()->setUser(['id' => 42, 'data' => $own] + $known);
        self::assertEquals($expected, $this->userOf($client));
        $client->reset();
        self::assertEquals($expected, $this->userOf($client, ['user' => ['id' => 42] + $known + $own]));
        self::assertNull($this->userOf($client));
    }

    public function test_the_ids_of_an_app(): void
    {
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        // The digits of the second id pass the check of a card number.
        foreach ([[7, '7'], ['4111111111111111', '4111111111111111'], ['user-7', 'user-7'], [self::EMAIL, self::EMAIL], [Uuid::fromString($uuid), $uuid], [str_repeat('é', 200), str_repeat('é', 125) . '...']] as [$id, $expected]) {
            $client = $this->client();
            $client->getScope()->setUser(['id' => $id]);
            self::assertSame(['id' => $expected], $this->userOf($client));
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function scrubOptions(): iterable
    {
        yield 'default' => [[]];
        yield 'with no scrubber' => [['scrub' => false]];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    #[DataProvider('scrubOptions')]
    public function test_a_credential_in_the_user_never_goes_out(array $options): void
    {
        $credentials = [
            'password' => 'hunter2', 'apiToken' => 'hunter2', 'api_key' => 'hunter2', 'client_secret' => 'hunter2', 'session' => ['id' => 'hunter2'], 'cookies' => ['a' => 'hunter2'],
            'card' => '4111 1111 1111 1111', 'pan' => 4111111111111111, 'link' => 'https://ana:hunter2@example.com', 'line' => 'password=hunter2', 'header' => 'Bearer hunter2hunter2',
            'json' => '{"password":"hunter2","city":"CDMX"}', 'mine' => 'hunter2',
        ];
        $client = $this->client($options + ['scrub_fields' => ['mine']]);
        $client->getScope()->setUser(['id' => 1, 'username' => 'Bearer hunter2hunter2', 'name' => '4111111111111111', 'email' => self::EMAIL, 'city' => 'CDMX', 'login' => $credentials, 'data' => ['deep' => ['deeper' => $credentials]]] + $credentials);
        $user = $this->userOf($client);
        $json = (string) json_encode($user);

        self::assertStringNotContainsString('hunter2', $json);
        self::assertStringNotContainsString('4111', $json);
        self::assertSame(['1', 'Bearer [Filtered]', '[Filtered]', self::EMAIL, 'CDMX'], [$user['id'] ?? null, $user['username'] ?? null, $user['name'] ?? null, $user['email'] ?? null, $user['data']['city'] ?? null]);
        self::assertSame(array_keys($credentials), array_keys($user['data']['login'] ?? []));
        self::assertSame(['[Filtered]', '[Filtered]', '[Filtered]'], [$user['data']['password'] ?? null, $user['data']['login']['password'] ?? null, $user['data']['deep']['deeper']['password'] ?? null]);
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function textsWithACredential(): iterable
    {
        foreach ([
            'https://TOKEN@github.com/acme/repo.git' => 'https://[Filtered]@github.com/acme/repo.git',
            'git+https://TOKEN@gitlab.example.com' => 'git+https://[Filtered]@gitlab.example.com',
            'https://TOKEN@sentinel.example.com/42' => 'https://[Filtered]@sentinel.example.com/42',
            'https:\/\/TOKEN@github.com\/acme' => 'https:\/\/[Filtered]@github.com\/acme',
            'https://TOKEN@localhost:8080/a@b' => 'https://[Filtered]@localhost:8080/a@b',
            'admin:TOKEN@proxy.example.com:8080' => 'admin:[Filtered]@proxy.example.com:8080',
            'admin:TOKEN@proxy:8080' => '[Filtered]@proxy:8080',
            'use admin:abc@TOKEN@proxy now' => 'use [Filtered]@proxy now',
            '//admin:TOKEN@proxy.example.com' => '//admin:[Filtered]@proxy.example.com',
            '//admin:TOKEN@proxy' => '//[Filtered]@proxy',
            'TOKEN@github.com/acme/repo.git' => '[Filtered]/acme/repo.git',
            'smtp://user@corp.com:TOKEN@mail.example.com' => 'smtp://[Filtered]@mail.example.com',
            'smtp://user@corp:TOKEN@mail' => 'smtp://[Filtered]@mail',
            'user@corp.com:TOKEN@mail' => '[Filtered]@mail',
            'https://admin:abc@TOKEN@host.example.com' => 'https://admin:[Filtered]@host.example.com',
            'https://admin:abc@TOKEN@host/x' => 'https://admin:[Filtered]@host/x',
            'https%3A%2F%2Fadmin%3ATOKEN%40host' => 'https%3A%2F%2Fadmin%3A[Filtered]%40host',
            'https%3a%2f%2fadmin%3aTOKEN%40host.example.com%2fx' => 'https%3a%2f%2fadmin%3a[Filtered]%40host.example.com%2fx',
            'admin%3ATOKEN%40host' => '[Filtered]%40host',
            '/cb?next=https%3A%2F%2Fx.com%2Fr%3Ftoken%3DTOKEN%26u%3Da%40b.com' => '/cb?next=[Filtered]%40b.com',
            '/cb?key2=TOKEN@b.com' => '/cb?key2=[Filtered]',
            'TOKEN@github.com:acme/x' => '[Filtered]:acme/x',
            'https://TOKEN:x-oauth-basic@github.com' => 'https://[Filtered]@github.com',
            'https://TOK"EN,x@github.com' => 'https://[Filtered]@github.com',
            'admin:TOK,EN@proxy' => '[Filtered]@proxy',
            'to=admin:TOKEN%40proxy' => 'to=admin:[Filtered]%40proxy',
            '["https://TOKEN@github.com"]' => '["https://[Filtered]@github.com"]',
            'x="https://TOKEN@github.com",y' => 'x="https://[Filtered]@github.com",y',
        ] as $text => $expected) {
            yield $text => [$text, $expected];
        }
    }

    #[DataProvider('textsWithACredential')]
    public function test_a_credential_in_a_url_never_goes_out(string $text, string $expected): void
    {
        foreach ([[], ['scrub' => false]] as $options) {
            $client = $this->client($options);
            $client->getScope()->setUser(['id' => 1, 'name' => $text, 'link' => $text, 'login' => ['urls' => [$text]]]);
            $user = $this->userOf($client);

            self::assertSame(['id' => '1', 'name' => $expected, 'data' => ['link' => $expected, 'login' => ['urls' => [$expected]]]], $user);
        }
    }

    public function test_a_bare_email_address_stays(): void
    {
        foreach ([
            'ana@example.com', "o'brien@example.com", "jos\u{e9}luis@example.com", 'ana+news@mail.example.co.uk', 'mailto:ana@example.com', 'MAILTO:ana@example.com', 'ana%40example.com',
            'Ana <ana@example.com>', 'Ana <ana@example.com>, Leo <leo@example.com>', 'a@example.com,b@example.com;c@example.com', '(ana@example.com)', '"ana@example.com"', "['ana@example.com','leo@example.com']",
            '{"contact":"ana@example.com","city":"CDMX"}', '{"json":"{\\"contact\\":\\"ana@example.com\\"}"}', 'Email: ana@example.com.', 'Is it ana@example.com?', 'ana@example.com: hello', "ana@example.com\nleo@example.com",
            'See https://example.com/a and ana@example.com', '@ana', 'ana @ example', 'a@b',
        ] as $text) {
            $client = $this->client();
            $client->getScope()->setUser(['id' => 1, 'note' => $text]);

            self::assertSame($text, $this->userOf($client)['data']['note'] ?? null);
        }
    }

    /**
     * Each text has many characters that can start a match.
     */
    public function test_the_rules_for_urls_need_linear_time(): void
    {
        $scrubber = (new Scrubber())->forUser();
        foreach (['//', '@', '//a@', 'a:', 'a:b,', 'a:b@', '%40', '%3A', '%2F%2F', '%2F%2Fa%40', 'a@b.co,', 'a@b.co', 'a%40b.co', '"a@b.co"', '\\"', '/\\', "'", ' a:', '//a:b@c'] as $part) {
            $times = [];
            foreach ([20_000, 80_000] as $size) {
                $text = str_repeat($part, intdiv($size, strlen($part)));
                $start = hrtime(true);
                $scrubber->scrubText($text);
                $times[] = (hrtime(true) - $start) / 1e6;
            }
            // With quadratic time, this text needs seconds.
            self::assertLessThan(250.0, $times[1], $part . ' ' . implode(' ', $times));
        }
    }

    public function test_the_allow_list_applies_to_the_user(): void
    {
        $client = $this->client(['scrub_allow' => ['pin_code', 'note_token']]);
        $client->getScope()->setUser(['id' => 1, 'pin_code' => '06050', 'other_pin' => '1234', 'note_token' => 'mts_' . str_repeat('0a', 16)]);

        // The rules for the values still apply.
        self::assertEquals(['pin_code' => '06050', 'other_pin' => '[Filtered]', 'note_token' => '[Filtered]'], $this->userOf($client)['data'] ?? null);
    }

    public function test_only_a_card_number_is_a_card_number(): void
    {
        $scrubber = (new Scrubber())->forUser();
        foreach (['4222222222222', '378282246310005', '4111-1111-1111-1111', 'card 5555555555554444.', '6304000000000000000'] as $card) {
            self::assertStringContainsString('[Filtered]', $scrubber->scrubText($card), $card);
        }
        // Some of these numbers pass the check of a card number.
        $phones = 0;
        for ($i = 0; $i < 200; $i++) {
            foreach ([sprintf('5215512345%03d', $i), sprintf('+5215512345%03d', $i), sprintf('+52 1 55 1234 5%03d', $i), sprintf('+491701234567%03d', $i)] as $phone) {
                self::assertSame($phone, $scrubber->scrubText($phone));
                $phones += (new Scrubber())->scrubText($phone) === $phone ? 0 : 1;
            }
        }
        self::assertGreaterThan(20, $phones);
    }

    public function test_the_filter_of_the_other_data_does_not_change(): void
    {
        $client = $this->client();
        $client->getScope()->setUser(['id' => 1, 'email' => self::EMAIL])->setExtra('note', self::EMAIL)->setContext('order', ['note' => self::EMAIL]);
        $client->addBreadcrumb('Mail to ' . self::EMAIL);
        $client->captureMessage('Mail to ' . self::EMAIL);
        $client->flush();
        $event = $this->transport->events()[0];

        self::assertSame(self::EMAIL, $event['user']['email'] ?? null);
        self::assertSame(1, substr_count((string) json_encode($event), self::EMAIL));
    }

    public function test_an_object_gives_only_its_id(): void
    {
        $order = Order::of(['id' => 42, 'email' => self::EMAIL, 'name' => 'Ana']);
        AppObject::$calls = [];
        $objects = [
            $order,
            (object) ['id' => 42, 'email' => self::EMAIL],
            new class {
                public string $email = 'ana@example.com';

                public function getAuthIdentifier(): int
                {
                    return 42;
                }
            },
        ];
        foreach ($objects as $object) {
            $client = $this->client(['send_user_email' => true, 'send_user_name' => true]);
            $client->getScope()->setUser($object);
            self::assertSame(['id' => '42'], $this->userOf($client));
            $client->reset();
            self::assertSame(['id' => '42'], $this->userOf($client, ['user' => $object]));

            $client = $this->client(['before_send' => static fn(array $event): array => ['user' => $object] + $event]);
            self::assertEquals(['id' => 42], $this->userOf($client));
        }
        self::assertSame([], AppObject::$calls);
        $without = [
            Order::of(['email' => self::EMAIL]),
            (object) ['email' => self::EMAIL],
            new class {
                public function getAuthIdentifier(): never
                {
                    throw new RuntimeException('The query did not load the id.');
                }
            },
        ];
        foreach ($without as $object) {
            $client = $this->client();
            $client->getScope()->setUser($object);
            self::assertNull($this->userOf($client));
        }
    }

    public function test_a_model_in_the_fields_gives_its_class_and_its_key(): void
    {
        $team = Order::of(['id' => 5, 'name' => 'Core', 'email' => self::EMAIL]);
        $client = $this->client();
        $client->getScope()->setUser(['id' => 1, 'team' => $team, 'teams' => [$team], 'data' => ['owner' => (new Customer())->setRawAttributes(['name' => 'Ana'])]]);

        $key = ['__class' => Order::class, 'id' => 5];
        self::assertEquals(['team' => $key, 'teams' => [$key], 'owner' => '[' . Customer::class . ']'], $this->userOf($client)['data'] ?? null);
    }

    public function test_the_data_in_model_keys_has_the_key_of_each_model(): void
    {
        $order = Order::of(['id' => 5, 'email' => self::EMAIL]);
        $data = ['order' => $order, 'list' => [['deep' => $order]], 'dto' => (object) ['order' => $order, 'n' => 1], 'orders' => collect([$order]), 'n' => 1];
        $key = ['__class' => Order::class, 'id' => 5];

        self::assertSame(
            ['order' => $key, 'list' => [['deep' => $key]], 'dto' => ['__class' => 'stdClass', 'order' => $key, 'n' => 1], 'orders' => [$key], 'n' => 1],
            Serializer::value(ModelKeys::in($data)),
        );
        // The full model still goes out in the other data.
        self::assertSame(['__class' => Order::class, 'id' => 5, 'email' => self::EMAIL], Serializer::value($order));
        $plain = ['a' => ['b' => 1], 'error' => new RuntimeException('x')];
        self::assertSame($plain, ModelKeys::in($plain));

        $client = $this->client();
        $client->captureMessage('Order {order} failed', params: ModelKeys::in(['order' => $order]));
        $client->flush();
        self::assertSame(['formatted' => 'Order [' . Order::class . '] failed', 'template' => 'Order {order} failed', 'params' => [$key]], $this->transport->events()[0]['message'] ?? null);
    }

    public function test_the_user_that_the_sdk_finds_has_only_the_id_and_the_address(): void
    {
        $found = new FoundUser(42, self::EMAIL, 'ana1', 'Ana Ruiz', '203.0.113.9');
        $expected = [
            [[], ['ip_address' => '203.0.113.9']],
            [['send_user_ip' => false], []],
            [['send_user_ip' => false, 'send_user_email' => true], ['email' => self::EMAIL]],
            [['send_user_ip' => false, 'send_user_name' => true], ['username' => 'ana1', 'name' => 'Ana Ruiz']],
            [['send_user_ip' => true], ['ip_address' => '203.0.113.9']],
        ];
        foreach ($expected as [$options, $fields]) {
            $client = $this->client($options);
            $client->addEventProcessor(static fn(array $event): array => $found->addTo($event, $client->options));
            self::assertSame(['id' => '42'] + $fields, $this->userOf($client));
        }
    }

    public function test_the_user_of_the_app_wins_over_the_user_that_the_sdk_finds(): void
    {
        $client = $this->client(['send_user_email' => true, 'send_user_ip' => true]);
        $client->addEventProcessor(static fn(array $event): array => (new FoundUser(42, 'other@example.com', ipAddress: '203.0.113.9'))->addTo($event, $client->options));

        $client->getScope()->setUser(['id' => 7]);
        self::assertSame(['id' => '7', 'ip_address' => '203.0.113.9'], $this->userOf($client));
        $client->getScope()->setUser(['id' => 7, 'ip_address' => '198.51.100.1']);
        self::assertSame(['id' => '7', 'ip_address' => '198.51.100.1'], $this->userOf($client));
        // A user of the app with no id is the found user with more fields.
        $client->getScope()->setUser(['email' => self::EMAIL, 'plan' => 'pro']);
        self::assertEquals(['id' => '42', 'email' => self::EMAIL, 'ip_address' => '203.0.113.9', 'data' => ['plan' => 'pro']], $this->userOf($client));
    }

    public function test_an_object_as_a_field_gives_its_text(): void
    {
        $client = $this->client();
        $send = fn(mixed $id): ?array => $this->userOf($client, ['user' => ['id' => $id, 'name' => 'Ana']]);

        self::assertSame(['id' => 'u-1', 'name' => 'Ana'], $send(new UserId('u-1')));
        self::assertSame(['id' => 'u-2', 'name' => 'Ana'], $send(new UserId('u-2')));
        self::assertSame(['id' => 'pro', 'name' => 'Ana'], $send(Plan::Pro));
        // Another object has no text, and its class name is not an id.
        $model = (new Customer())->setRawAttributes(['id' => 7]);
        foreach ([new UserId('broken'), new \stdClass(), $model, new \ArrayObject([1]), static fn(): int => 1] as $object) {
            self::assertSame(['name' => 'Ana'], $send($object));
        }
        self::assertSame(['id' => '1', 'username' => 'pro', 'name' => '2026-01-02T03:04:05+00:00'], $this->userOf($client, ['user' => ['id' => 1, 'username' => Plan::Pro, 'name' => new \DateTimeImmutable('2026-01-02T03:04:05+00:00'), 'email' => $model]]));

        // The id of the user object can also be an object.
        $user = new \stdClass();
        $user->id = new UserId('u-3');
        self::assertSame(['id' => 'u-3'], $this->userOf($client, ['user' => $user]));

        // Two objects with the same text are the same person.
        $client->getScope()->setUser(['id' => new UserId('u-1'), 'plan' => Plan::Pro]);
        self::assertSame(['id' => 'u-1', 'name' => 'Ana', 'data' => ['plan' => 'pro']], $send(new UserId('u-1')));
        self::assertSame(['id' => 'u-2', 'name' => 'Ana'], $send(new UserId('u-2')));
    }

    /**
     * @return iterable<string, array{object, string|null}>
     */
    public static function objectsAsAName(): iterable
    {
        $object = static fn(string $text): object => new class ($text) implements \Stringable, \JsonSerializable {
            public function __construct(private readonly string $text) {}

            public function __toString(): string
            {
                return $this->text;
            }

            /**
             * @return array<string, string>
             */
            public function toArray(): array
            {
                return ['text' => $this->text];
            }

            public function jsonSerialize(): string
            {
                return $this->text;
            }
        };
        yield 'a UUID' => [Uuid::fromString('0190a5e2-7f3b-7c4a-9d2e-1f0a2b3c4d5e'), '0190a5e2-7f3b-7c4a-9d2e-1f0a2b3c4d5e'];
        yield 'an amount' => [$object('12.50 MXN'), '12.50 MXN'];
        yield 'an email address' => [$object(self::EMAIL), self::EMAIL];
        yield 'a text in brackets' => [$object('[Ana]'), '[Ana]'];
        yield 'an empty text' => [$object(''), ''];
        yield 'data that gives JSON' => [$object(' {"id":7,"curp":"ROWA900101"}'), null];
        yield 'a list that gives JSON' => [$object('[{"id":7,"curp":"ROWA900101"}]'), null];
        yield 'an empty list' => [$object('[]'), null];
        yield 'a collection' => [new class ([['curp' => 'ROWA900101']]) extends \ArrayIterator implements \Stringable {
            public function __toString(): string
            {
                return 'ROWA900101';
            }
        }, null];
    }

    /**
     * A collection of a framework has a text with all its rows.
     */
    #[DataProvider('objectsAsAName')]
    public function test_only_an_object_that_is_one_value_gives_its_text(object $value, ?string $expected): void
    {
        $fields = $expected === null ? [] : ['name' => $expected];

        self::assertSame(['id' => '1'] + $fields, $this->userOf($this->client(), ['user' => ['id' => 1, 'name' => $value]]));
    }

    public function test_null_removes_the_user(): void
    {
        $client = $this->client(['send_user_ip' => true]);
        $client->addEventProcessor(static fn(array $event): array => (new FoundUser(42, ipAddress: '203.0.113.9'))->addTo($event, $client->options));
        $client->getScope()->setUser(['id' => 7, 'email' => self::EMAIL]);
        $client->getScope()->setUser(null);

        self::assertNull($this->userOf($client));
        self::assertSame(['id' => '7', 'ip_address' => '203.0.113.9'], $this->userOf($client, ['user' => ['id' => 7]]));
        // The next request finds its own user.
        $client->reset();
        self::assertSame(['id' => '42', 'ip_address' => '203.0.113.9'], $this->userOf($client));
    }

    public function test_the_fields_of_two_users_stay_apart(): void
    {
        $client = $this->client();
        $client->getScope()->setUser(['id' => 7, 'email' => self::EMAIL]);

        self::assertSame(['id' => '8'], $this->userOf($client, ['user' => ['id' => 8]]));
        self::assertEquals(['id' => '7', 'email' => self::EMAIL, 'name' => 'Ana'], $this->userOf($client, ['user' => ['id' => '7', 'name' => 'Ana']]));
        self::assertNull($this->userOf($client, ['user' => null]));
    }

    public function test_the_user_does_not_stay_after_its_work(): void
    {
        $client = $this->client();
        $user = ['id' => 7, 'email' => self::EMAIL, 'phone' => '+52 55 1234 5678'];
        $client->withScope(function (Scope $scope) use ($client, $user): void {
            $scope->setUser($user);
            self::assertNotNull($this->userOf($client));
        });
        self::assertNull($this->userOf($client));
        $client->pushScope()->setUser($user);
        $client->popScope();
        self::assertNull($this->userOf($client));
        $client->getScope()->setUser($user);
        $client->reset();
        self::assertNull($this->userOf($client));
    }

    public function test_before_send_sees_and_changes_the_final_user(): void
    {
        $seen = null;
        $client = $this->client(['before_send' => static function (array $event) use (&$seen): array {
            $seen = $event['user'] ?? null;
            $event['user'] = ['id' => 'masked', 'email' => 'x@example.com'];

            return $event;
        }]);
        $client->getScope()->setUser(['id' => 7, 'email' => self::EMAIL, 'plan' => 'pro', 'password' => 'x']);

        self::assertSame(['id' => 'masked', 'email' => 'x@example.com'], $this->userOf($client));
        self::assertEquals(['id' => '7', 'email' => self::EMAIL, 'data' => ['plan' => 'pro', 'password' => '[Filtered]']], $seen);

        $client = $this->client(['before_send' => static fn(array $event): array => ['user' => null] + $event]);
        $client->getScope()->setUser(['id' => 7]);
        self::assertNull($this->userOf($client));
    }

    public function test_the_limits_of_the_user_stay(): void
    {
        $many = [];
        for ($i = 0; $i < 1000; $i++) {
            $many['f' . $i] = $i;
        }
        $client = $this->client();
        $client->getScope()->setUser(['id' => 7, 'email' => str_repeat('a', 300) . '@example.com', 'bio' => str_repeat('a ', 5000), 'deep' => [[[['x']]]]] + $many);
        $user = $this->userOf($client);

        self::assertSame(256, strlen($user['email'] ?? ''));
        self::assertSame(1024, strlen($user['data']['bio'] ?? ''));
        self::assertSame([['[Truncated]']], $user['data']['deep'] ?? null);
        self::assertCount(101, $user['data'] ?? []);
        self::assertSame('[902 more keys]', $user['data']['...'] ?? null);
    }
}
