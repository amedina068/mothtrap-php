<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use ArrayObject;
use Exception;
use LogicException;
use Mothtrap\Client;
use Mothtrap\Options;
use Mothtrap\Scope;
use Mothtrap\Scrubber;
use Mothtrap\Tests\Support\Schema;
use Mothtrap\Transport\MemoryTransport;
use Mothtrap\UserFields;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * The data that the app gives must be in the event: the code of an exception,
 * the fields of a user and the tags for all events.
 */
final class AppDataTest extends TestCase
{
    private MemoryTransport $transport;

    /** @var list<string> */
    private array $logged = [];

    /**
     * @param  array<string, mixed>  $options
     */
    private function client(array $options = []): Client
    {
        $this->transport = new MemoryTransport();
        $this->logged = [];

        return new Client(new Options($options + [
            'transport' => $this->transport,
            'release' => null,
            'mode' => 'request',
            'logger' => function (string $line): void {
                $this->logged[] = $line;
            },
        ]));
    }

    /**
     * @return array<mixed>
     */
    private function lastEvent(Client $client): array
    {
        $client->flush();
        $events = $this->transport->events();
        self::assertNotSame([], $events);
        $event = json_decode((string) json_encode($events[count($events) - 1]), true);
        Schema::assertValidEvent($events[count($events) - 1]);

        return $event;
    }

    public function test_the_code_of_an_exception_is_in_the_event(): void
    {
        $client = $this->client();
        $client->captureException(new RuntimeException('x', 1042));
        self::assertSame(['code' => 1042], $this->lastEvent($client)['contexts']['exception']);

        $client->captureException(new RuntimeException('x'));
        self::assertArrayNotHasKey('exception', $this->lastEvent($client)['contexts']);
    }

    public function test_the_sqlstate_of_a_database_error_is_in_the_event(): void
    {
        $client = $this->client();
        try {
            (new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]))->exec('select * from missing');
            self::fail('The query must fail.');
        } catch (PDOException $error) {
            $client->captureException($error);
        }

        self::assertSame(['code' => 'HY000', 'sqlstate' => 'HY000'], $this->lastEvent($client)['contexts']['exception']);
    }

    public function test_a_strange_code_does_not_go_out(): void
    {
        $client = $this->client();
        foreach ([str_repeat('x', 65), ['a'], new ArrayObject(), '', '0'] as $code) {
            $client->captureException(new class ($code) extends Exception {
                public function __construct(mixed $code)
                {
                    parent::__construct('x');
                    $this->code = $code;
                }
            });
            self::assertArrayNotHasKey('exception', $this->lastEvent($client)['contexts']);
        }
    }

    public function test_the_exception_context_of_the_app_stays(): void
    {
        $client = $this->client();
        $client->getScope()->setContext('exception', ['code' => 'PAY-7', 'step' => 'charge']);
        $client->captureException(new RuntimeException('x', 5));

        self::assertEquals(['code' => 'PAY-7', 'step' => 'charge'], $this->lastEvent($client)['contexts']['exception']);
    }

    public function test_the_properties_of_an_http_client_never_go_out(): void
    {
        $client = $this->client(['send_exception_properties' => true]);
        $client->captureException(new class ('x', 7) extends Exception {
            public string $orderId = 'A-1';

            public string $config = 'c1';

            public string $request = 'r1';

            public string $response = 'r2';

            public string $Headers = 'h1';
        });

        self::assertEquals(['orderId' => 'A-1', 'code' => 7], $this->lastEvent($client)['contexts']['exception']);
    }

    public function test_an_unknown_user_field_goes_to_user_data(): void
    {
        $client = $this->client();
        $client->getScope()->setUser(['id' => 7, 'plan' => 'pro', 'team_id' => 3, 'api_token' => 'abc', 'data' => ['plan' => 'gold', 'age' => 5]]);
        $client->captureMessage('x');

        self::assertEquals(['id' => 7, 'data' => ['plan' => 'gold', 'age' => 5, 'team_id' => 3, 'api_token' => '[Filtered]']], $this->lastEvent($client)['user']);
        self::assertSame([], $this->logged);
    }

    public function test_the_personal_fields_obey_their_options_also_in_user_data(): void
    {
        $user = ['id' => 7, 'email' => 'ana@example.com', 'name' => 'Ana', 'ip' => '203.0.113.9', 'data' => ['userName' => 'ana1', 'ip_address' => '203.0.113.9', 'plan' => 'pro']];
        $client = $this->client(['debug' => true]);
        $client->getScope()->setUser($user);
        $client->captureMessage('x');
        $client->captureMessage('x');

        self::assertSame(['id' => 7, 'data' => ['plan' => 'pro']], $this->lastEvent($client)['user']);
        // One line for each field, one time for each process.
        self::assertCount(5, $this->logged);
        foreach (['send_user_email', 'send_user_name', 'send_user_ip'] as $option) {
            self::assertStringContainsString($option, implode("\n", $this->logged));
        }
        self::assertStringNotContainsString('ana', strtolower(implode("\n", $this->logged)));

        $client = $this->client(['send_user_name' => true, 'send_user_ip' => true]);
        $client->getScope()->setUser($user);
        $client->captureMessage('x');
        self::assertEquals(['id' => 7, 'name' => 'Ana', 'data' => ['ip' => '203.0.113.9', 'userName' => 'ana1', 'ip_address' => '203.0.113.9', 'plan' => 'pro']], $this->lastEvent($client)['user']);
        self::assertSame([], $this->logged);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function userFields(): iterable
    {
        foreach (['first_name', 'lastName', 'full-name', 'nickname', 'surname', 'display_name', 'user_name', 'apellidos'] as $name) {
            yield $name => [$name, 'send_user_name'];
        }
        foreach (['phone', 'mobile', 'address', 'street', 'birthday', 'birth_date', 'dob', 'homeAddress', 'phone_number', 'address2', 'birthdate'] as $name) {
            yield $name => [$name, 'scrub_allow'];
        }
        foreach (['last_login_ip', 'currentSignInIp', 'lastLoginIP', 'ips', 'ipv4', 'lastIPv6', 'ip-address', 'IPAddress', 'remote_addr', 'ip_country'] as $name) {
            yield $name => [$name, 'send_user_ip'];
        }
        yield 'email_address' => ['email_address', 'send_user_email'];
        foreach (['zip', 'shipping', 'tip', 'plan', 'plan_name', 'company_name', 'rename', 'phone_verified', 'address_id', 'tenant', 'description'] as $name) {
            yield $name => [$name, null];
        }
    }

    #[DataProvider('userFields')]
    public function test_a_private_field_that_the_sdk_moves_needs_its_option(string $name, ?string $option): void
    {
        $user = ['id' => 7, $name => 'value-1'];
        $client = $this->client(['debug' => true]);
        $client->getScope()->setUser($user);
        $client->captureMessage('x');
        $data = $this->lastEvent($client)['user']['data'] ?? [];

        self::assertSame(match ($option) {
            null => [$name => 'value-1'],
            'scrub_allow' => [$name => '[Filtered]'],
            default => [],
        }, $data);
        self::assertCount($option === null ? 0 : 1, $this->logged);
        self::assertStringContainsString((string) $option, $this->logged[0] ?? '');
        self::assertStringContainsString($option === null ? '' : $name, $this->logged[0] ?? '');
        self::assertStringNotContainsString('value-1', $this->logged[0] ?? '');

        if ($option !== null) {
            $client = $this->client(['debug' => true, $option => $option === 'scrub_allow' ? [$name] : true]);
            $client->getScope()->setUser($user);
            $client->captureMessage('x');
            self::assertSame([$name => 'value-1'], $this->lastEvent($client)['user']['data']);
            self::assertSame([], $this->logged);
        }
    }

    public function test_a_private_field_inside_a_moved_field_obeys_the_same_rules(): void
    {
        $client = $this->client();
        $client->getScope()->setUser(['id' => 7, 'plan' => ['name' => 'pro'], 'profile' => (object) ['firstName' => 'Ana', 'phone' => '55 1234', 'logins' => [['ip' => '203.0.113.9', 'n' => 1]]]]);
        $client->captureMessage('x');

        self::assertEquals([
            'plan' => ['name' => 'pro'],
            'profile' => ['__class' => 'stdClass', 'phone' => '[Filtered]', 'logins' => ['[Truncated]']],
        ], $this->lastEvent($client)['user']['data']);
    }

    public function test_the_data_that_the_app_wrote_itself_stays(): void
    {
        $client = $this->client(['debug' => true]);
        $data = ['first_name' => 'Ana', 'phone' => '55 1234', 'last_login_ip' => '203.0.113.9'];
        $client->getScope()->setUser(['id' => 7, 'data' => $data]);
        $client->captureMessage('x');

        self::assertSame($data, $this->lastEvent($client)['user']['data']);
        self::assertSame([], $this->logged);
    }

    public function test_infer_ip_does_not_go_to_user_data(): void
    {
        $client = $this->client(['debug' => true]);
        $client->getScope()->setUser(['id' => 7, 'infer_ip' => 'never']);
        $client->captureMessage('x');

        self::assertSame(['id' => 7], $this->lastEvent($client)['user']);
        self::assertSame([], $this->logged);
    }

    /**
     * About 2.4 MB of JSON, inside all the limits of the serializer.
     *
     * @return array<string, array<string, string>>
     */
    private static function twoMegabytes(): array
    {
        $rows = [];
        for ($i = 0; $i < 80; $i++) {
            for ($j = 0; $j < 30; $j++) {
                $rows['r' . $i]['c' . $j] = str_repeat('x', 1000);
            }
        }

        return $rows;
    }

    public function test_the_moved_fields_of_a_user_never_cost_the_event(): void
    {
        $client = $this->client();
        $client->getScope()->setUser(['id' => 7, 'plan' => 'pro', 'history' => self::twoMegabytes(), 'data' => ['age' => 5]])->setExtra('order', ['id' => 42]);
        self::assertNotNull($client->captureException(new RuntimeException('x')));
        $event = $this->lastEvent($client);

        self::assertSame(5, $event['user']['data']['age']);
        self::assertStringContainsString('too large', $event['user']['data']['history']);
        self::assertSame(['order' => ['id' => 42]], $event['extra']);
        self::assertNotEmpty($event['exceptions'][0]['frames'][0]['context']);
    }

    public function test_the_data_of_an_integration_goes_away_before_the_data_of_the_app(): void
    {
        $client = $this->client(['max_buffer_items' => 100]);
        $client->addEventProcessor(static function (array $event) use ($client): array {
            $client->removeFirst(['contexts', 'framework_data']);
            $client->removeFirst(['contexts', 'mine', 'added'], ['extra', 'added'], ['extra', 'missing', 'x']);
            $event['contexts']['framework_data'] = self::twoMegabytes();
            $event['contexts']['mine']['added'] = 'small';
            $event['extra']['added'] = 'small';

            return $event;
        });
        $own = array_slice(self::twoMegabytes(), 0, 20);
        $client->getScope()->setExtra('own', $own)->setContext('mine', ['a' => 1]);
        for ($i = 0; $i < 5; $i++) {
            self::assertNotNull($client->captureMessage('x'));
        }
        $event = $this->lastEvent($client);

        self::assertEquals(['own' => $own, 'added' => 'small'], $event['extra']);
        self::assertSame(['a' => 1, 'added' => 'small'], $event['contexts']['mine']);
        self::assertSame(['_mothtrap'], array_keys($event['contexts']['framework_data']));
        self::assertCount(5, $this->transport->events());
    }

    public function test_an_id_object_and_many_fields_have_the_limits_of_the_sdk(): void
    {
        $client = $this->client();
        $user = ['id' => Uuid::fromString('550e8400-e29b-41d4-a716-446655440000')];
        for ($i = 0; $i < 100_000; $i++) {
            $user['f' . $i] = $i;
        }
        $client->getScope()->setUser($user);
        $client->captureMessage('x');
        $event = $this->lastEvent($client);

        self::assertSame('550e8400-e29b-41d4-a716-446655440000', $event['user']['data']['id']);
        self::assertLessThanOrEqual(101, count($event['user']['data']));
    }

    public function test_the_tags_of_the_options_are_in_all_events(): void
    {
        $client = $this->client(['tags' => ['region' => 'mx', 'blue' => true, 'none' => null, 'n' => 5]]);
        self::assertSame([], $this->logged);
        $client->getScope()->setTag('region', 'us')->setTag('own', 'x');
        $client->captureMessage('x');
        self::assertEquals(['region' => 'us', 'own' => 'x', 'blue' => 'true', 'n' => '5'], $this->lastEvent($client)['tags']);

        $client->reset();
        $client->pushScope();
        $client->withScope(static fn(Scope $scope): Scope => $scope->clear());
        $client->captureException(new LogicException('x'));
        self::assertEquals(['region' => 'mx', 'blue' => 'true', 'n' => '5'], $this->lastEvent($client)['tags']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function longSecrets(): iterable
    {
        yield 'the password of a URL' => ['https://bob:PRIVATEPRIVATEPRIVATE@host'];
        yield 'a value in JSON' => ['{"pass' . 'word":"PRIVATEPRIVATEPRIVATE"}'];
        yield 'a very long value in JSON' => ['{"pass' . 'word":"' . str_repeat('PRIVATE ', 2000) . '"}'];
        yield 'an email address' => ['PRIVATEPRIVATEPRIVATE@example.com'];
    }

    #[DataProvider('longSecrets')]
    public function test_a_cut_does_not_hide_a_secret_from_the_scrubber(string $secret): void
    {
        foreach ([200, 1024, 8192] as $limit) {
            // The cut is in the first word PRIVATE.
            $text = str_repeat('é', $limit - 6 - (int) strpos($secret, 'PRIVATE') - 3) . ' ' . $secret;
            $client = $this->client(['send_exception_properties' => true, 'include_frame_vars' => true]);
            $client->addBreadcrumb($text, data: ['a' => $text]);
            $error = new class ($text) extends RuntimeException {
                public string $note = '';
            };
            $error->note = $text;
            $data = ['extra' => ['a' => $text, 'b' => ['c' => $text], $text => 1], 'contexts' => ['x' => ['y' => $text]], 'tags' => ['t' => $text], 'fingerprint' => [$text], 'transaction' => $text, 'user' => ['id' => 1, 'note' => $text]];
            $client->captureException($error, fields: $data);
            $client->captureMessage($text);
            $client->captureMessage('{a} {b}', 'info', ['a' => $text, 'b' => new RuntimeException($text)]);
            $client->flush();

            self::assertCount(3, $this->transport->events());
            foreach ($this->transport->events() as $event) {
                // The source lines of this file have the words of the test.
                array_walk_recursive($event, static function (mixed $value, int|string $key) use ($limit): void {
                    self::assertFalse(str_contains($key . (is_string($value) ? $value : ''), 'éé') && str_contains($key . (is_string($value) ? $value : ''), 'PRI'), "{$key} with {$limit}");
                });
            }
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function textsWithALongSecret(): iterable
    {
        $long = str_repeat('iVBORw0KGgo', 1300);
        yield 'JSON' => ['{"order":991,"signature":"' . $long . '","error":"x"}', '{"order":991,"signature":"[Filtered]'];
        yield 'a pair' => ['Order 991 refused. signature=' . $long, 'Order 991 refused. signature=[Filtered]'];
        yield 'a key in PEM form' => ["The key of tenant 7: -----BEGIN PRIVATE KEY-----\n" . $long, 'The key of tenant 7: [Filtered]'];
    }

    #[DataProvider('textsWithALongSecret')]
    public function test_the_data_before_a_long_secret_stays(string $text, string $start): void
    {
        $client = $this->client();
        $client->captureException(new RuntimeException($text), fields: ['extra' => ['a' => $text]]);
        $event = $this->lastEvent($client);

        self::assertStringStartsWith($start, $event['extra']['a'] ?? '');
        self::assertStringStartsWith($start, $event['exceptions'][0]['message'] ?? '');
        self::assertStringNotContainsString('iVBORw0KGgo', (string) json_encode([$event['extra'], $event['exceptions'][0]['message']]));
    }

    public function test_a_text_of_the_app_that_looks_like_the_mark_does_not_let_a_secret_out(): void
    {
        $start = 'Order 991 [Filtered ';
        // The end of the address is after the part that the SDK reads.
        $text = $start . str_repeat('a ', 1500) . 'https://bob:PRI' . 'VATE' . str_repeat('x', 100) . '@db.example.com/x';
        $cut = (new Scrubber())->scrubStart($text, 1024);

        self::assertStringStartsWith($start, $cut);
        self::assertStringNotContainsString('VATE', $cut);
    }

    public function test_the_note_of_a_text_that_pcre_cannot_read_stays_after_a_cut(): void
    {
        $limit = (string) ini_get('pcre.backtrack_limit');
        $jit = (string) ini_get('pcre.jit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');
        try {
            $text = (new Scrubber())->scrubStart(str_repeat('word a=b "x": y ', 1000), 1024);
        } finally {
            ini_set('pcre.jit', $jit);
            ini_set('pcre.backtrack_limit', $limit);
        }

        self::assertSame(Scrubber::NOT_SCRUBBED, $text);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function jsonTexts(): iterable
    {
        yield 'a card as a number' => ['{"pan": 4111111111111111}', '4111'];
        yield 'a card in a list' => ['[4111111111111111]', '4111'];
        yield 'an email as a key' => ['{"jane.doe@example.com": 2}', 'jane'];
        yield 'a secret key as a key' => ['{"sk_live_' . 'abcdefghijklmnop1234": 1}', 'abcdef'];
        yield 'a URL as a key' => ['{"https://u:hunter2pw@db": 1}', 'hunter2'];
        $lines = ['-----BEGIN PRIVATE KEY-----', str_repeat('QUJDREVGR0hJSktM', 4), str_repeat('TU5PUFFSU1RVVldY', 4), '-----END PRIVATE KEY-----'];
        yield 'a private key in a list' => [(string) json_encode($lines), 'QUJD'];
        yield 'a private key in a nested list' => [(string) json_encode(['key_lines' => $lines], JSON_PRETTY_PRINT), 'TU5P'];
    }

    #[DataProvider('jsonTexts')]
    public function test_a_json_text_gets_the_rules_for_the_keys_and_for_the_text(string $json, string $secret): void
    {
        $client = $this->client();
        $client->captureMessage($json, fields: ['extra' => ['a' => $json, 'b' => ['c' => $json]]]);
        $event = $this->lastEvent($client);
        self::assertStringContainsString('Filtered', $event['extra']['a'] ?? '');
        self::assertStringNotContainsString($secret, (string) json_encode($event));

        $body = (new Scrubber())->scrubBody($json);
        self::assertStringContainsString('Filtered', $body);
        self::assertStringNotContainsString($secret, $body);
        self::assertSame('{"country":{"code":"MX"},"n":[1,2.5,null]}', (new Scrubber())->scrubBody('{"country": {"code": "MX"}, "n": [1, 2.5, null]}'));
    }

    public function test_a_uuid_has_no_card_number(): void
    {
        $scrubber = new Scrubber();
        // The digits of each UUID have a number that passes the check.
        foreach (['a4111111-1111-4111-8111-1abcdefabcde', '4111111a-0000-4242-8242-424242424242'] as $id) {
            self::assertSame(['id' => $id, 'text' => "Order 2026-12-24-{$id} failed"], $scrubber->scrubDeep(['id' => $id, 'text' => "Order 2026-12-24-{$id} failed"]));
        }
        $id = 'a4111111-1111-4111-8111-1abcdefabcde';
        self::assertSame("[Filtered] {$id}-[Filtered] {$id}", $scrubber->scrubText("4111 1111 1111 1111 {$id}-4111111111111111 {$id}"));
        self::assertSame('x[Filtered]', $scrubber->scrubText('x4111-1111-1111-1111'));
    }

    public function test_a_nested_name_stays_only_under_a_group_or_a_product(): void
    {
        $fields = ['profile' => ['name' => 'Ana'], 'emergency_contact' => ['name' => 'Ana', 'relation' => 'sister'], 'contacts' => [['name' => 'Ana', 'n' => 1]], 'team' => ['name' => 'Core', 'owner' => ['name' => 'Ana', 'id' => 5]],
            'currentTeam' => ['name' => 'Core'], 'companies' => [['name' => 'Acme']], 'team_owner' => ['name' => 'Ana', 'id' => 5]];
        $kept = ['profile' => [], 'emergency_contact' => ['relation' => 'sister'], 'contacts' => [['n' => 1]], 'team' => ['name' => 'Core', 'owner' => ['id' => 5]],
            'currentTeam' => ['name' => 'Core'], 'companies' => [['name' => 'Acme']], 'team_owner' => ['id' => 5]];

        self::assertSame($kept, (new UserFields(new Options(), new Scrubber()))->filterMoved($fields));
        self::assertSame($fields, (new UserFields(new Options(['send_user_name' => true]), new Scrubber()))->filterMoved($fields));
        foreach (['team', 'plan', 'company', 'organization', 'organisation', 'tenant', 'role', 'group', 'project', 'store', 'shop', 'teams', 'plans', 'companies', 'organizations', 'organisations', 'tenants', 'roles', 'groups', 'projects', 'stores', 'shops'] as $parent) {
            self::assertSame([$parent => ['name' => 'x']], (new UserFields(new Options(), new Scrubber()))->filterMoved([$parent => ['name' => 'x']]), $parent);
        }
    }

    public function test_a_long_text_with_no_secret_has_the_same_cut_as_before(): void
    {
        $text = str_repeat('A usual text, ñ. ', 1000);
        $client = $this->client();
        $client->captureMessage($text, fields: ['extra' => ['a' => $text]]);
        $event = $this->lastEvent($client);

        self::assertSame(mb_substr($text, 0, 8189) . '...', $event['message']['formatted'] ?? null);
        self::assertSame(['a' => mb_substr($text, 0, 1021) . '...'], $event['extra'] ?? null);
    }

    public function test_the_moved_user_fields_have_the_key_rules_also_with_no_scrubber(): void
    {
        $client = $this->client(['scrub' => false]);
        $client->captureMessage('a', fields: [
            'user' => ['id' => 1, 'plan' => 'pro', 'api_token' => 'x', 'card' => ['pin2' => 'x'], 'data' => ['remember_token' => 'the app wrote this']],
            'extra' => ['token' => 'the app turned the scrubber off'],
        ]);
        $event = $this->lastEvent($client);

        self::assertEquals(['id' => 1, 'data' => ['plan' => 'pro', 'api_token' => '[Filtered]', 'card' => ['pin2' => '[Filtered]'], 'remember_token' => 'the app wrote this']], $event['user'] ?? null);
        self::assertSame(['token' => 'the app turned the scrubber off'], $event['extra'] ?? null);
    }

    public function test_the_properties_of_an_exception_have_no_request_and_no_answer(): void
    {
        $error = new class ('a') extends RuntimeException {
            public string $requestHeaders = 'private';

            public string $responseBody = 'private';

            public string $requestBodyValues = 'private';

            public string $response_data = 'private';

            public string $body = 'private';

            public string $HTTPResponse = 'private';

            public string $doc = 'private';

            public string $lastContent = 'private';

            public string $resp = 'private';

            public string $req = 'private';

            public string $chat_history = 'private';

            public string $args = 'private';

            public string $kwargs = 'private';

            public string $request_id = 'r1';

            public int $responseStatus = 502;

            public string $somebody = 'usual';
        };
        $client = $this->client(['send_exception_properties' => true]);
        $client->captureException($error);
        $event = $this->lastEvent($client);

        self::assertEquals(['request_id' => 'r1', 'responseStatus' => 502, 'somebody' => 'usual'], $event['contexts']['exception'] ?? null);
    }
}
