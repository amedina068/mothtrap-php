<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use LogicException;
use Mothtrap\Client;
use Mothtrap\Level;
use Mothtrap\Options;
use Mothtrap\Scope;
use Mothtrap\Tests\Fixtures\Thrower;
use Mothtrap\Tests\Support\Schema;
use Mothtrap\Transport\MemoryTransport;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class ClientTest extends TestCase
{
    private MemoryTransport $transport;

    /**
     * @param  array<string, mixed>  $options
     */
    private function client(array $options = []): Client
    {
        $this->transport = new MemoryTransport();

        return new Client(new Options($options + [
            'transport' => $this->transport,
            'release' => 'shop@2.4.0',
            'environment' => 'testing',
            'server_name' => 'web-1',
            'project_root' => dirname(__DIR__, 2),
        ]));
    }

    private function caught(): Throwable
    {
        try {
            (new Thrower())->outer();
        } catch (Throwable $error) {
            return $error;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function onlyEvent(Client $client): array
    {
        $client->flush();
        $events = $this->transport->events();
        self::assertCount(1, $events);

        return $events[0];
    }

    public function test_an_exception_makes_a_valid_event(): void
    {
        $client = $this->client();
        $id = $client->captureException($this->caught());
        $client->flush();

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', (string) $id);
        $batch = $this->transport->batches[0];
        Schema::assertValidBatch($batch);
        self::assertSame($id, $batch['items'][0]['id']);
        self::assertSame('mothtrap.php', $batch['sdk']['name']);

        $event = $batch['items'][0]['data'];
        self::assertSame('error', $event['level']);
        self::assertSame('php', $event['platform']);
        self::assertSame('shop@2.4.0', $event['release']);
        self::assertSame('testing', $event['environment']);
        self::assertSame('web-1', $event['server_name']);
        self::assertSame(RuntimeException::class, $event['exceptions'][0]['type']);
        self::assertSame('thrown by inner', $event['exceptions'][0]['message']);
        self::assertSame(['type' => 'generic', 'handled' => true], $event['exceptions'][0]['mechanism']);
        self::assertSame('php', $event['contexts']['runtime']['name']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $event['timestamp']);
    }

    public function test_a_chain_is_newest_first(): void
    {
        $client = $this->client();
        $client->captureException(new LogicException('outer', 0, new RuntimeException('inner')));
        $event = $this->onlyEvent($client);

        self::assertSame(['outer', 'inner'], array_column($event['exceptions'], 'message'));
        self::assertSame('chained', $event['exceptions'][1]['mechanism']['type']);
        Schema::assertValidEvent($event);
    }

    public function test_the_same_exception_object_is_sent_one_time(): void
    {
        $client = $this->client();
        $error = $this->caught();

        self::assertNotNull($client->captureException($error));
        self::assertNull($client->captureException($error));
        self::assertTrue($client->wasCaptured($error));
    }

    public function test_ignored_exceptions_are_dropped(): void
    {
        $client = $this->client(['ignore_exceptions' => [RuntimeException::class]]);

        self::assertNull($client->captureException(new RuntimeException('x')));
        self::assertNotNull($client->captureException(new LogicException('x')));
    }

    public function test_a_sample_rate_of_zero_drops_each_event(): void
    {
        $client = $this->client(['sample_rate' => 0]);

        self::assertNull($client->captureMessage('x'));
    }

    public function test_enabled_false_sends_nothing(): void
    {
        $client = $this->client(['enabled' => false]);

        self::assertNull($client->captureException(new RuntimeException('x')));
        self::assertSame([], $client->flush());
    }

    public function test_a_message_keeps_its_template(): void
    {
        $client = $this->client();
        $client->captureMessage('Order {order} failed', Level::Warning, ['order' => 42]);
        $event = $this->onlyEvent($client);

        self::assertSame(['formatted' => 'Order 42 failed', 'template' => 'Order {order} failed', 'params' => [42]], $event['message']);
        self::assertSame('warning', $event['level']);
        Schema::assertValidEvent($event);
    }

    public function test_a_message_with_no_placeholder_has_no_template(): void
    {
        $client = $this->client();
        $client->captureMessage('Plain text', 'notice');

        self::assertSame(['formatted' => 'Plain text'], $this->onlyEvent($client)['message']);
    }

    public function test_attach_stacktrace_adds_the_stack_of_the_caller(): void
    {
        $client = $this->client(['attach_stacktrace' => true]);
        $client->captureMessage('With stack');
        $event = $this->onlyEvent($client);

        self::assertSame(__FUNCTION__, substr($event['stacktrace']['frames'][0]['function'], -strlen(__FUNCTION__)));
        Schema::assertValidEvent($event);
    }

    public function test_the_scope_applies_to_the_event(): void
    {
        $client = $this->client();
        $client->configureScope(static function (Scope $scope): void {
            $scope->setTag('tenant', 'acme')
                ->setContext('order', ['id' => 7])
                ->setExtra('cart', ['items' => 2])
                ->setFingerprint(['checkout', '{{ default }}'])
                ->setTransaction('POST /checkout/{order}')
                ->setUser(['id' => 42]);
        });
        $client->addBreadcrumb('first step', 'app');
        $client->addBreadcrumb('second step', 'app', 'user', Level::Warning, ['a' => 1]);
        $client->captureMessage('With scope');
        $event = $this->onlyEvent($client);

        self::assertSame(['tenant' => 'acme'], $event['tags']);
        self::assertSame(['id' => 7], $event['contexts']['order']);
        self::assertSame(['cart' => ['items' => 2]], $event['extra']);
        self::assertSame(['checkout', '{{ default }}'], $event['fingerprint']);
        self::assertSame('POST /checkout/{order}', $event['transaction']);
        self::assertSame(['id' => 42], $event['user']);
        self::assertSame(['first step', 'second step'], array_column($event['breadcrumbs'], 'message'));
        self::assertSame('user', $event['breadcrumbs'][1]['type']);
        Schema::assertValidEvent($event);
    }

    public function test_with_scope_changes_only_the_callback(): void
    {
        $client = $this->client();
        $client->withScope(static function (Scope $scope) use ($client): void {
            $scope->setTag('inside', 'yes');
            $client->captureMessage('inside');
        });
        $client->captureMessage('outside');
        $client->flush();
        $events = $this->transport->events();

        self::assertSame(['inside' => 'yes'], $events[0]['tags']);
        self::assertArrayNotHasKey('tags', $events[1]);
    }

    public function test_push_scope_starts_with_no_breadcrumbs_and_pop_goes_back(): void
    {
        $client = $this->client();
        $client->getScope()->setTag('worker', 'yes');
        $client->addBreadcrumb('before the job');
        $client->pushScope()->setTag('job', 'first');
        $client->addBreadcrumb('in the job');
        $client->captureMessage('in the job');
        $client->popScope();
        $client->captureMessage('after the job');
        $client->flush();
        [$inJob, $after] = $this->transport->events();

        self::assertSame(['in the job'], array_column($inJob['breadcrumbs'], 'message'));
        self::assertSame(['worker' => 'yes', 'job' => 'first'], $inJob['tags']);
        self::assertSame(['before the job'], array_column($after['breadcrumbs'], 'message'));
        self::assertSame(['worker' => 'yes'], $after['tags']);
    }

    public function test_more_fields_go_into_the_event(): void
    {
        $client = $this->client();
        $client->captureMessage('x', Level::Error, [], ['logger' => 'stack', 'extra' => ['a' => 1]]);
        $client->captureException(new RuntimeException('y'), [], null, ['logger' => 'stack']);
        $client->flush();
        [$message, $exception] = $this->transport->events();

        self::assertSame('stack', $message['logger']);
        self::assertSame(['a' => 1], $message['extra']);
        self::assertSame('stack', $exception['logger']);
    }

    public function test_the_user_has_only_the_id_by_default(): void
    {
        $client = $this->client();
        $client->getScope()->setUser(['id' => 42, 'email' => 'ana@example.com', 'name' => 'Ana', 'ip_address' => '203.0.113.9']);
        $client->captureMessage('x');

        self::assertSame(['id' => 42], $this->onlyEvent($client)['user']);
    }

    public function test_the_options_allow_more_user_fields(): void
    {
        $client = $this->client(['send_user_email' => true, 'send_user_ip' => true, 'send_user_name' => true]);
        $client->getScope()->setUser(['id' => 42, 'email' => 'ana@example.com', 'name' => 'Ana', 'ip_address' => '203.0.113.9']);
        $client->captureMessage('x');

        self::assertSame(['id' => 42, 'email' => 'ana@example.com', 'name' => 'Ana', 'ip_address' => '203.0.113.9'], $this->onlyEvent($client)['user']);
    }

    public function test_before_send_can_change_or_drop_an_event(): void
    {
        $client = $this->client(['before_send' => static function (array $event, ?Throwable $hint): ?array {
            if ($hint instanceof LogicException) {
                return null;
            }
            $event['tags'] = ['changed' => 'yes'];

            return $event;
        }]);

        self::assertNull($client->captureException(new LogicException('drop')));
        $client->captureException(new RuntimeException('keep'));
        self::assertSame(['changed' => 'yes'], $this->onlyEvent($client)['tags']);
    }

    public function test_a_failing_before_send_drops_the_event_and_does_not_throw(): void
    {
        $logged = [];
        $client = $this->client([
            'before_send' => static fn(): never => throw new LogicException('bad hook'),
            'logger' => static function (string $message) use (&$logged): void {
                $logged[] = $message;
            },
        ]);

        // before_send can remove private data, so the event must not go out.
        self::assertNull($client->captureMessage('x'));
        self::assertSame(0, $client->pending());
        self::assertStringContainsString('before_send failed, so the SDK dropped the event: bad hook', $logged[0]);
    }

    public function test_before_breadcrumb_can_drop_a_breadcrumb(): void
    {
        $client = $this->client(['before_breadcrumb' => static fn(array $crumb): ?array => ($crumb['message'] ?? '') === 'secret' ? null : $crumb]);
        $client->addBreadcrumb('secret');
        $client->addBreadcrumb('public');
        $client->captureMessage('x');

        self::assertSame(['public'], array_column($this->onlyEvent($client)['breadcrumbs'], 'message'));
    }

    public function test_the_breadcrumbs_keep_the_newest(): void
    {
        $client = $this->client(['max_breadcrumbs' => 3]);
        foreach (range(1, 5) as $n) {
            $client->addBreadcrumb('crumb ' . $n);
        }
        $client->captureMessage('x');

        self::assertSame(['crumb 3', 'crumb 4', 'crumb 5'], array_column($this->onlyEvent($client)['breadcrumbs'], 'message'));
    }

    public function test_the_scrubber_removes_secrets(): void
    {
        $client = $this->client();
        $client->getScope()->setExtra('form', ['email' => 'a@b.c', 'password' => 'hunter2']);
        $client->addBreadcrumb('call', 'http', 'http', Level::Info, ['url' => 'https://api.example.com/?token=abc&page=1']);
        $client->captureMessage('Card 4111 1111 1111 1111 refused');
        $event = $this->onlyEvent($client);

        self::assertSame('[Filtered]', $event['extra']['form']['password']);
        self::assertSame('https://api.example.com/?token=[Filtered]&page=1', $event['breadcrumbs'][0]['data']['url']);
        self::assertSame('Card [Filtered] refused', $event['message']['formatted']);
    }

    public function test_scrub_false_keeps_the_values(): void
    {
        $client = $this->client(['scrub' => false]);
        $client->getScope()->setExtra('password', 'hunter2');
        $client->captureMessage('x');

        self::assertSame('hunter2', $this->onlyEvent($client)['extra']['password']);
    }

    public function test_a_huge_extra_fits_the_budget(): void
    {
        $deep = ['a' => ['b' => ['c' => ['d' => ['e' => ['f' => ['g' => 'deep']]]]]]];
        $wide = [];
        for ($i = 0; $i < 1000; $i++) {
            $wide['k' . $i] = str_repeat('v', 5000);
        }
        $client = $this->client();
        $client->getScope()->setExtra('deep', $deep)->setExtra('wide', $wide)->setExtra('long', str_repeat('x', 100_000));
        $client->captureMessage('x');
        $event = $this->onlyEvent($client);

        self::assertLessThanOrEqual(1024 * 1024, strlen((string) json_encode($event)));
        self::assertSame(1024, strlen($event['extra']['long']));
        self::assertCount(101, $event['extra']['wide']);
        self::assertSame('[Truncated]', $event['extra']['deep']['a']['b']['c']['d']);
        Schema::assertValidEvent($event);
    }

    public function test_empty_objects_are_removed_and_lists_become_objects(): void
    {
        $client = $this->client();
        $client->captureEvent([
            'timestamp' => '2026-12-16T10:00:00.000Z',
            'level' => 'error',
            'platform' => 'php',
            'message' => ['formatted' => 'x'],
            'extra' => [],
            'tags' => [],
            'contexts' => ['list' => ['a', 'b'], 'empty' => []],
        ]);
        $client->flush();
        $batch = $this->transport->batches[0];
        $json = (string) json_encode($batch);

        self::assertStringNotContainsString('"extra"', $json);
        self::assertStringContainsString('"list":{"0":"a","1":"b"}', $json);
        Schema::assertValidJson($json);
    }

    public function test_an_event_processor_can_add_data(): void
    {
        $client = $this->client();
        $client->addEventProcessor(static function (array $event): array {
            $event['tags']['processed'] = 'yes';

            return $event;
        });
        $client->captureMessage('x');

        self::assertSame('yes', $this->onlyEvent($client)['tags']['processed']);
    }

    public function test_the_sdk_object_names_the_integrations(): void
    {
        $client = $this->client(['sdk' => ['name' => 'mothtrap.php.laravel', 'version' => '0.1.0']]);
        $client->addIntegration('log_channel');
        $client->captureMessage('x');
        $client->flush();
        $sdk = $this->transport->batches[0]['sdk'];

        self::assertSame('mothtrap.php.laravel', $sdk['name']);
        self::assertSame(['log_channel'], $sdk['integrations']);
    }

    public function test_worker_mode_sends_after_50_items(): void
    {
        $client = $this->client(['mode' => 'worker']);
        foreach (range(1, 50) as $n) {
            $client->captureMessage('item ' . $n);
        }

        self::assertCount(1, $this->transport->batches);
        self::assertSame(0, $client->pending());
    }

    public function test_request_mode_waits_for_the_flush(): void
    {
        $client = $this->client(['mode' => 'request']);
        foreach (range(1, 60) as $n) {
            $client->captureMessage('item ' . $n);
        }

        self::assertCount(0, $this->transport->batches);
        self::assertSame(60, $client->pending());
    }

    public function test_no_url_means_no_send(): void
    {
        $logged = [];
        $client = new Client(new Options(['url' => null, 'key' => null, 'release' => null, 'logger' => static function (string $message) use (&$logged): void {
            $logged[] = $message;
        }]));

        self::assertFalse($client->isEnabled());
        self::assertNull($client->captureMessage('x'));
        self::assertStringContainsString('no URL or no key', $logged[0]);
    }

    public function test_a_browser_key_logs_a_warning(): void
    {
        $logged = [];
        new Client(new Options(['url' => 'http://localhost', 'key' => 'rbp_fedcba9876543210fedcba9876543210', 'release' => null, 'logger' => static function (string $message) use (&$logged): void {
            $logged[] = $message;
        }]));

        self::assertStringContainsString('browser key', $logged[0]);
    }

    public function test_a_reset_inside_with_scope_does_not_throw_and_leaves_no_data(): void
    {
        $client = $this->client();
        $client->getScope()->setTag('base', 'old');
        $result = $client->withScope(static function (Scope $scope) use ($client): string {
            $scope->setTag('inner', 'x');
            $client->reset();

            return 'done';
        });
        $client->captureMessage('after');

        self::assertSame('done', $result);
        self::assertArrayNotHasKey('tags', $this->onlyEvent($client));
    }

    public function test_with_scope_goes_back_to_its_own_scope_after_a_push_with_no_pop(): void
    {
        $client = $this->client();
        $client->getScope()->setTag('base', 'yes');
        $client->withScope(static function () use ($client): void {
            $client->pushScope()->setTag('inner', 'x');
        });
        $client->captureMessage('after');

        self::assertSame(['base' => 'yes'], (array) $this->onlyEvent($client)['tags']);
    }

    public function test_an_event_with_no_message_and_no_exceptions_gets_no_id(): void
    {
        $logged = [];
        $client = $this->client(['logger' => static function (string $line) use (&$logged): void {
            $logged[] = $line;
        }]);

        self::assertNull($client->captureEvent([]));
        self::assertNull($client->captureEvent(['level' => 'error', 'exceptions' => []]));
        self::assertSame(0, $client->pending());
        self::assertCount(1, $logged);
        self::assertStringContainsString('no message and no exceptions', $logged[0]);
    }
}
