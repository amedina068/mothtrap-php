<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\Client;
use Mothtrap\Event\RequestCollector;
use Mothtrap\Options;
use Mothtrap\Tests\Fixtures\SecretThrower;
use Mothtrap\Tests\Support\Schema;
use Mothtrap\Transport\MemoryTransport;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * The repro cases of the security audit of 2026-12-16 (P1 to P4 and P15).
 * No secret of a case can be in the batch.
 */
final class PrivacyTest extends TestCase
{
    private MemoryTransport $transport;

    /**
     * @param  array<string, mixed>  $options
     */
    private function client(array $options = []): Client
    {
        $this->transport = new MemoryTransport();

        return new Client(new Options($options + [
            'url' => 'https://errors.example.com',
            'key' => 'rbs_' . str_repeat('a', 32),
            'transport' => $this->transport,
            'release' => null,
            'project_root' => dirname(__DIR__, 2),
            'request_body' => 'always',
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function onlyEvent(Client $client): array
    {
        $client->flush();
        Schema::assertValidBatch($this->transport->batches[0]);
        $events = $this->transport->events();
        self::assertCount(1, $events);

        return $events[0];
    }

    /**
     * @param  list<string>  $secrets
     */
    private function assertNoSecret(array $secrets): void
    {
        $wire = (string) json_encode($this->transport->batches, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $wire, "The secret {$secret} left the app.");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function server(): array
    {
        return [
            'REQUEST_METHOD' => 'POST',
            'HTTP_HOST' => 'app.test',
            'REQUEST_URI' => '/reset/' . str_repeat('9f3a', 16) . '?x=1',
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => '40',
            'HTTP_REFERER' => 'https://app.test/reset?token=abc123',
            'HTTP_ORIGIN' => 'https://app:origin-pw@app.test',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
            'REMOTE_ADDR' => '10.0.0.1',
        ];
    }

    public function test_p1_secret_values_in_an_exception_message_are_filtered(): void
    {
        $client = $this->client();
        $client->captureException(new RuntimeException(
            "SQLSTATE[23000]: Duplicate entry 'bob@example.com' (SQL: insert into users (email,password) values (bob@example.com, \$2y\$10\$abcdefghijklmnopqrstuv))",
        ));

        $event = $this->onlyEvent($client);

        self::assertStringStartsWith("SQLSTATE[23000]: Duplicate entry '[Filtered]'", $event['exceptions'][0]['message']);
        $this->assertNoSecret(['bob@example.com', '$2y$10$abcdefghijklmnopqrstuv']);
    }

    public function test_p1_secret_values_in_messages_and_breadcrumbs_are_filtered(): void
    {
        $client = $this->client();
        $client->addBreadcrumb('Login for ana@example.com with Bearer abcdef123456');
        $client->captureMessage('Call failed with token=t0k3n-value and key rbs_0123456789abcdef0123456789abcdef');

        $event = $this->onlyEvent($client);

        self::assertSame('Call failed with token=[Filtered] and key [Filtered]', $event['message']['formatted']);
        self::assertSame('Login for [Filtered] with Bearer [Filtered]', $event['breadcrumbs'][0]['message']);
        $this->assertNoSecret(['ana@example.com', 'abcdef123456', 't0k3n-value', 'rbs_0123']);
    }

    public function test_p2_a_nested_query_parameter_keeps_its_key_name(): void
    {
        $client = $this->client();
        $request = (new RequestCollector($client->options))->collect(self::server(), [
            'user' => ['password' => 'hunter2', 'name' => 'ana'],
            'ids' => ['1', '2'],
        ]);
        self::assertNotNull($request);
        $client->captureEvent(['level' => 'error', 'platform' => 'php', 'timestamp' => '2026-12-16T10:00:00.000Z', 'request' => $request['request'], 'message' => ['formatted' => 'x']]);

        $event = $this->onlyEvent($client);

        self::assertSame(
            ['user[password]' => '[Filtered]', 'user[name]' => 'ana', 'ids' => ['1', '2']],
            $event['request']['query'],
        );
        $this->assertNoSecret(['hunter2']);
    }

    public function test_p3_the_new_words_the_referer_and_the_forwarded_ip(): void
    {
        $client = $this->client();
        $request = (new RequestCollector($client->options))->collect(self::server(), [
            'signature' => 'SIGVAL',
            'code' => 'OAUTHCODE',
            'PHPSESSID' => 'sess1',
            'otp' => '123456',
        ]);
        self::assertNotNull($request);
        $client->captureEvent(['level' => 'error', 'platform' => 'php', 'timestamp' => '2026-12-16T10:00:00.000Z', 'request' => $request['request'], 'message' => ['formatted' => 'x']]);

        $event = $this->onlyEvent($client);

        self::assertSame('https://app.test/reset?token=[Filtered]', $event['request']['headers']['Referer']);
        self::assertSame('https://app:[Filtered]@app.test', $event['request']['headers']['Origin']);
        self::assertArrayNotHasKey('X-Forwarded-For', $event['request']['headers']);
        $this->assertNoSecret(['SIGVAL', 'OAUTHCODE', 'sess1', '123456', 'abc123', 'origin-pw', '203.0.113.9']);
    }

    public function test_p3_the_forwarded_ip_is_sent_when_the_app_sends_the_ip(): void
    {
        $client = $this->client(['send_user_ip' => true]);
        $request = (new RequestCollector($client->options))->collect(self::server());

        self::assertNotNull($request);
        self::assertSame('203.0.113.9', $request['request']['headers']['X-Forwarded-For']);
    }

    public function test_p4_a_json_body_that_does_not_parse_is_scrubbed(): void
    {
        $client = $this->client();
        $request = (new RequestCollector($client->options))->collect(self::server(), [], [], static fn(): string => '{"password":"hunter2",}');
        self::assertNotNull($request);
        $client->captureEvent(['level' => 'error', 'platform' => 'php', 'timestamp' => '2026-12-16T10:00:00.000Z', 'request' => $request['request'], 'message' => ['formatted' => 'x']]);

        $event = $this->onlyEvent($client);

        self::assertSame('{"password":"[Filtered]",}', $event['request']['body']);
        $this->assertNoSecret(['hunter2']);
    }

    public function test_p4_a_sensitive_placeholder_is_not_filled(): void
    {
        $client = $this->client();
        $client->captureMessage('Login for {password} failed for {user}', 'error', ['password' => 'hunter3', 'user' => 'ana']);

        $event = $this->onlyEvent($client);

        self::assertSame('Login for [Filtered] failed for ana', $event['message']['formatted']);
        self::assertSame('Login for {password} failed for {user}', $event['message']['template']);
        self::assertSame(['[Filtered]', 'ana'], $event['message']['params']);
        $this->assertNoSecret(['hunter3']);
    }

    public function test_p4_message_params_get_the_text_rules(): void
    {
        $client = $this->client();
        $client->captureMessage('Mail to {to} failed', 'error', ['to' => 'bob@example.com']);

        $event = $this->onlyEvent($client);

        self::assertSame(['[Filtered]'], $event['message']['params']);
        $this->assertNoSecret(['bob@example.com']);
    }

    public function test_p4_tags_the_transaction_and_the_url_path_are_scrubbed(): void
    {
        $client = $this->client();
        $client->configureScope(static function ($scope): void {
            $scope->setTag('api_token', 'tag-secret')->setTag('owner', 'bob@example.com')->setTag('plan', 'pro');
            $scope->setTransaction('POST /reset/' . str_repeat('9f3a', 16));
        });
        $request = (new RequestCollector($client->options))->collect(self::server());
        self::assertNotNull($request);
        $client->captureEvent(['level' => 'error', 'platform' => 'php', 'timestamp' => '2026-12-16T10:00:00.000Z', 'request' => $request['request'], 'message' => ['formatted' => 'x']]);

        $event = $this->onlyEvent($client);

        self::assertSame(['api_token' => '[Filtered]', 'owner' => '[Filtered]', 'plan' => 'pro'], $event['tags']);
        self::assertSame('POST /reset/[Filtered]', $event['transaction']);
        self::assertSame('http://app.test/reset/[Filtered]', $event['request']['url']);
        $this->assertNoSecret(['tag-secret', 'bob@example.com', '9f3a9f3a']);
    }

    public function test_p15_source_lines_get_the_text_rules(): void
    {
        $client = $this->client();
        try {
            (new SecretThrower())->connect();
        } catch (Throwable $error) {
            $client->captureException($error);
        }

        $event = $this->onlyEvent($client);

        $lines = [];
        foreach ($event['exceptions'][0]['frames'] as $frame) {
            $lines[] = implode("\n", [...$frame['context']['pre'] ?? [], $frame['context']['line'] ?? '', ...$frame['context']['post'] ?? []]);
        }
        self::assertStringContainsString("redis://app:[Filtered]@cache.internal:6379'", implode("\n", $lines));
        $this->assertNoSecret(['hunter2-in-source']);
    }

    public function test_the_text_rules_apply_to_extra_contexts_and_query_values(): void
    {
        $client = $this->client();
        $client->getScope()->setExtra('note', 'mail ana@example.com with password=hunter2')->setContext('job', ['line' => 'token=abc123xyz']);
        $client->captureMessage('x', fields: ['request' => [
            'query' => ['q' => 'bearer abcdef123456', 'page' => '2'],
            'cookies' => ['theme' => 'password=hunter3'],
        ], 'user' => ['id' => '1', 'data' => ['bio' => 'write to bob@example.com']]]);
        $client->flush();

        $this->assertNoSecret(['ana@example.com', 'hunter2', 'abc123xyz', 'abcdef123456', 'hunter3', 'bob@example.com']);
        self::assertSame('2', $this->transport->events()[0]['request']['query']['page']);
    }

    /**
     * The complete event, with the URLs in each place that has a URL rule.
     *
     * @param  list<string>  $fields
     * @return array{headers: array<string, string>, url: string, scope: string, event: string}
     */
    private function urls(string $url, array $fields = []): array
    {
        $client = $this->client(['scrub_fields' => $fields]);
        $client->addBreadcrumb('from the scope', data: ['url' => $url]);
        $client->captureMessage('x', fields: [
            'request' => ['url' => $url, 'headers' => ['Referer' => $url, 'origin' => $url]],
            'breadcrumbs' => [['timestamp' => '2026-12-23T10:00:00.000Z', 'message' => 'of the event', 'data' => ['url' => $url]]],
        ]);
        $event = $this->onlyEvent($client);

        return ['headers' => $event['request']['headers'], 'url' => $event['request']['url'], 'scope' => $event['breadcrumbs'][0]['data']['url'], 'event' => $event['breadcrumbs'][1]['data']['url']];
    }

    public function test_a_key_rule_wins_over_the_url_rule(): void
    {
        $url = 'https://shop.example.com/pay?x=1';

        // Version 0.4.0 gives the same event.
        self::assertSame([
            'headers' => ['Referer' => '[Filtered]', 'origin' => '[Filtered]'],
            'url' => $url,
            'scope' => '[Filtered]',
            'event' => '[Filtered]',
        ], $this->urls($url, ['referer', 'origin', 'url']));
    }

    public function test_the_url_rule_keeps_the_card_rule(): void
    {
        $clean = 'https://shop.example.com/pay?[Filtered]#card=[Filtered]';

        self::assertSame([
            'headers' => ['Referer' => $clean, 'origin' => $clean],
            'url' => $clean,
            'scope' => $clean,
            'event' => $clean,
        ], $this->urls('https://shop.example.com/pay?4111111111111111#card=4242424242424242'));
    }

    public function test_the_url_rule_filters_the_query_and_the_user_info(): void
    {
        $clean = 'https://ana:[Filtered]@shop.example.com/reset/[Filtered]?token=[Filtered]&page=2#top';

        self::assertSame([
            'headers' => ['Referer' => $clean, 'origin' => $clean],
            'url' => $clean,
            'scope' => $clean,
            'event' => $clean,
        ], $this->urls('https://ana:hunter2@shop.example.com/reset/0123456789abcdef0123456789abcdef01?token=abc&page=2#top'));
    }

    public function test_the_scrub_option_off_keeps_the_values(): void
    {
        $client = $this->client(['scrub' => false]);
        $client->captureMessage('Login for {password} failed', 'error', ['password' => 'hunter3']);

        self::assertSame('Login for hunter3 failed', $this->onlyEvent($client)['message']['formatted']);
    }

    public function test_the_fingerprint_and_the_template_are_scrubbed(): void
    {
        $client = $this->client();
        $client->getScope()->setFingerprint(['{{ default }}', 'user ana@example.com', 'password=hunter2']);
        $client->captureMessage('login of bob@example.com in {shop}', params: ['shop' => 'centro']);

        $event = $this->onlyEvent($client);
        self::assertSame(['{{ default }}', 'user [Filtered]', 'password=[Filtered]'], $event['fingerprint']);
        self::assertSame('login of [Filtered] in {shop}', $event['message']['template']);
        $this->assertNoSecret(['ana@', 'bob@', 'hunter2']);
    }

    public function test_the_source_lines_of_a_message_stack_are_scrubbed(): void
    {
        $client = $this->client(['attach_stacktrace' => true]);
        $this->login($client);

        self::assertStringContainsString('captureMessage', $this->onlyEvent($client)['stacktrace']['frames'][0]['context']['line']);
        $this->assertNoSecret([strrev('ECRUOS-NI-TERC3S')]);
    }

    private function login(Client $client): void
    {
        $password = 'S3CRET-IN-SOURCE';
        $client->captureMessage('login');
    }
}
