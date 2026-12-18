<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\Client;
use Mothtrap\Http\HttpResponse;
use Mothtrap\Options;
use Mothtrap\Release;
use Mothtrap\SdkLogger;
use Mothtrap\Serializer;
use Mothtrap\Tests\Fixtures\CountingCollection;
use Mothtrap\Tests\Support\FakeHttpClient;
use Mothtrap\Transport\HttpTransport;
use Mothtrap\Transport\MemoryStateStore;
use Mothtrap\Transport\MemoryTransport;
use Mothtrap\Transport\SendState;
use Mothtrap\Uuid;
use PHPUnit\Framework\TestCase;

/**
 * The repro cases of the security audit of 2026-12-16: P8 to P13 and P17.
 */
final class HardeningTest extends TestCase
{
    private const KEY = 'rbs_0123456789abcdef0123456789abcdef';

    /** @var list<string> */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $dir) {
            self::removeTree($dir);
        }
    }

    private static function removeTree(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            unlink($path);

            return;
        }
        if (! is_dir($path)) {
            return;
        }
        foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
            self::removeTree($path . '/' . $entry);
        }
        rmdir($path);
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/mothtrap-hardening-' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        $this->cleanup[] = $dir;

        return $dir;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function client(array $options = [], ?MemoryTransport $transport = null): Client
    {
        return new Client(new Options($options + [
            'transport' => $transport ?? new MemoryTransport(),
            'release' => null,
            'project_root' => null,
        ]));
    }

    public function test_p8_a_large_collection_is_not_serialized_in_full(): void
    {
        $collection = new CountingCollection(array_map('strval', range(1, 3000)));

        $value = Serializer::value($collection);

        self::assertSame(0, $collection->serialized);
        self::assertIsArray($value);
        self::assertCount(Serializer::MAX_KEYS + 1, $value);
        self::assertSame('[2900 more items]', $value[Serializer::MAX_KEYS]);
    }

    public function test_p8_a_small_collection_still_uses_json_serialize(): void
    {
        $collection = new CountingCollection(['a', 'b']);

        self::assertSame(['a', 'b'], Serializer::value($collection));
        self::assertSame(1, $collection->serialized);
    }

    public function test_p8_the_shutdown_path_runs_no_json_serialize(): void
    {
        $transport = new MemoryTransport();
        $client = $this->client([], $transport);
        $collection = new CountingCollection(['a']);
        $client->configureScope(static fn($scope) => $scope->setExtra('items', $collection));

        $client->captureEvent($client->eventFactory()->fromFatalError('Allowed memory size exhausted', __FILE__, __LINE__, E_ERROR));
        $client->captureException(new \RuntimeException('after'), ['type' => 'php.shutdown', 'handled' => false, 'synthetic' => true]);
        $client->flush();

        self::assertSame(0, $collection->serialized);
        self::assertCount(2, $transport->events());
        self::assertSame('[' . CountingCollection::class . ']', $transport->events()[0]['extra']['items']);
    }

    public function test_p9_a_breadcrumb_keeps_no_live_object(): void
    {
        $client = $this->client();
        $order = new \stdClass();
        $order->status = 'new';
        $client->addBreadcrumb('order', data: ['order' => $order]);
        $order->status = 'paid';

        $crumb = $client->getScope()->getBreadcrumbs()[0];

        self::assertSame(['__class' => 'stdClass', 'status' => 'new'], $crumb['data']['order'] ?? null);
    }

    public function test_p10_before_send_that_captures_does_not_recurse(): void
    {
        $calls = 0;
        $client = null;
        $client = $this->client(['before_send' => static function (array $event) use (&$calls, &$client): array {
            $calls++;
            if ($calls < 5) {
                $client?->captureMessage('logged from before_send');
            }

            return $event;
        }]);

        self::assertNotNull($client->captureMessage('first'));
        self::assertSame(1, $calls);
        self::assertNotNull($client->captureMessage('second'));
        self::assertSame(2, $calls);
    }

    public function test_p11_retry_after_is_capped_at_300_seconds(): void
    {
        $store = new MemoryStateStore();
        $state = new SendState($store);

        $state->block([], HttpTransport::retryAfter('999999999') ?? 0.0);
        $state->applyRateLimitHeader('999999999:error:key');

        self::assertSame(300.0, HttpTransport::retryAfter('999999999'));
        self::assertTrue($state->isBlocked('event'));
        $limits = $store->get('mothtrap.limits');
        self::assertIsArray($limits);
        foreach ($limits as $until) {
            self::assertLessThanOrEqual(microtime(true) + 300, $until);
        }
    }

    public function test_p11_two_keys_on_one_store_do_not_share_the_state(): void
    {
        $store = new MemoryStateStore();
        $refused = new FakeHttpClient();
        $refused->queue(new HttpResponse(401, [], '{"error":{"code":"invalid_key","message":"x"}}'));
        $other = new FakeHttpClient();
        $first = new Client(new Options(['url' => 'https://a.example.com', 'key' => self::KEY, 'state_store' => $store, 'http_client' => $refused, 'release' => null, 'project_root' => null, 'logger' => static fn(string $message) => null]));
        $second = new Client(new Options(['url' => 'https://a.example.com', 'key' => 'rbs_' . str_repeat('b', 32), 'state_store' => $store, 'http_client' => $other, 'release' => null, 'project_root' => null]));

        $first->captureMessage('x');
        $first->flush();
        $second->captureMessage('y');
        $second->flush();

        self::assertNotNull($first->state()->disabledReason());
        self::assertNull($second->state()->disabledReason());
        self::assertCount(1, $other->requests);
    }

    public function test_p12_the_retries_of_a_worker_stop_after_15_seconds(): void
    {
        $http = new FakeHttpClient();
        for ($i = 0; $i < 4; $i++) {
            $http->queue(new HttpResponse(503, ['retry-after' => '10'], ''));
        }
        $waits = [];
        $options = new Options(['url' => 'https://errors.example.com', 'key' => self::KEY, 'release' => null, 'project_root' => null, 'mode' => 'worker']);
        $transport = new HttpTransport($options, new SendState(new MemoryStateStore()), new SdkLogger(static fn(string $message) => null), $http, static function (float $seconds) use (&$waits): void {
            $waits[] = $seconds;
        });

        $transport->send([['type' => 'event', 'id' => Uuid::v4(), 'data' => ['timestamp' => '2026-12-16T10:00:00.000Z', 'level' => 'error', 'platform' => 'php']]], ['name' => 'mothtrap.php', 'version' => '0.1.0']);

        self::assertSame([10.0], $waits);
        self::assertCount(2, $http->requests);
    }

    public function test_p13_a_head_ref_outside_the_git_folder_is_refused(): void
    {
        $dir = $this->tempDir();
        mkdir($dir . '/.git');
        file_put_contents($dir . '/secret.txt', 'deadbeef' . str_repeat('0', 32) . "\n");
        file_put_contents($dir . '/.git/HEAD', "ref: ../secret.txt\n");
        self::assertNull(Release::fromGit($dir));

        mkdir($dir . '/sub/.git', 0777, true);
        file_put_contents($dir . '/sub/.git/HEAD', "ref: ../../secret.txt\n");
        self::assertNull(Release::fromGit($dir . '/sub'));
    }

    public function test_p13_a_gitdir_pointer_must_name_a_git_folder(): void
    {
        $dir = $this->tempDir();
        mkdir($dir . '/elsewhere');
        file_put_contents($dir . '/elsewhere/HEAD', 'deadbeef' . str_repeat('0', 32) . "\n");
        mkdir($dir . '/app');
        file_put_contents($dir . '/app/.git', 'gitdir: ' . $dir . "/elsewhere\n");

        self::assertNull(Release::fromGit($dir . '/app'));
    }

    public function test_p17_reset_drops_the_pushed_scopes(): void
    {
        $client = $this->client();
        $client->getScope()->setTag('request', 'one');
        $client->pushScope()->setTag('job', 'a');
        $client->pushScope();

        $client->reset();
        $client->getScope()->setTag('request', 'two');
        $client->popScope();

        self::assertSame(['request' => 'two'], $client->getScope()->applyTo([])['tags'] ?? null);
    }
}
