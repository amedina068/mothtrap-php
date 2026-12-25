<?php

declare(strict_types=1);

// The php-plain driver of the contract suite. contract/README.md describes
// what each scenario does.

require __DIR__ . '/../../../vendor/autoload.php';

use Mothtrap\Client;
use Mothtrap\Level;
use Mothtrap\Mothtrap;
use Mothtrap\Options;
use Mothtrap\Scope;
use Mothtrap\Transport\FileStateStore;
use Mothtrap\Transport\MemoryStateStore;

$scenario = $argv[1] ?? '';
$output = ['ok' => true];

function done(array $output): void
{
    echo json_encode($output, JSON_UNESCAPED_SLASHES) . "\n";
}

/**
 * Each client has its own state store, so no scenario sees the state of
 * another one.
 *
 * @param  array<string, mixed>  $options
 */
function client(array $options = []): Client
{
    $pause = getenv('MOTHTRAP_OUTAGE_PAUSE_MS');

    return Mothtrap::init($options + ['mode' => 'worker', 'key' => getenv('MOTHTRAP_SERVER_KEY'), 'state_store' => new MemoryStateStore()]
        + ($pause === false ? [] : ['outage_pause' => (int) $pause / 1000]));
}

/**
 * Sends each message with one capture and one flush.
 */
function send(Client $client, string ...$messages): void
{
    foreach ($messages as $message) {
        $client->captureMessage($message);
        $client->flush();
    }
}

function wait_for_the_pause(): void
{
    usleep(((int) getenv('MOTHTRAP_OUTAGE_PAUSE_MS') + 500) * 1000);
}

/**
 * Captures messages, then flushes one time.
 *
 * @return array{captured: int, app_ms: int}
 */
function capture_many(int $count): array
{
    $client = client();
    $started = hrtime(true);
    for ($n = 1; $n <= $count; $n++) {
        $client->captureMessage('Limit ' . $n);
    }
    $client->flush();

    return ['captured' => $count, 'app_ms' => intdiv(hrtime(true) - $started, 1_000_000)];
}

/**
 * Gives a new, empty folder for a state store and removes it after the call.
 * So a run never sees the pause or the refusal of an earlier run.
 *
 * @param  callable(string): void  $run
 */
function with_state_folder(callable $run): void
{
    $folder = sys_get_temp_dir() . '/mothtrap-contract-' . bin2hex(random_bytes(8));
    mkdir($folder, 0o700);
    try {
        $run($folder);
    } finally {
        foreach (glob($folder . '/*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($folder . '/*') ?: [] as $directory) {
            rmdir($directory);
        }
        rmdir($folder);
    }
}

/**
 * Starts one PHP process for each message, all at the same time. The
 * processes share the state store in the folder.
 */
function send_from_processes(string $folder, string ...$messages): void
{
    $processes = [];
    foreach ($messages as $message) {
        $process = proc_open([PHP_BINARY, __FILE__, 'outage_shared_process', $folder, $message], [1 => STDERR], $pipes);
        if ($process === false) {
            throw new RuntimeException('Cannot start a process.');
        }
        $processes[] = $process;
    }
    $codes = array_map(proc_close(...), $processes);
    if (array_filter($codes) !== []) {
        throw new RuntimeException('A process failed. The exit codes are ' . implode(', ', $codes) . '.');
    }
}

function contract_inner(): never
{
    $GLOBALS['inner_line'] = __LINE__ + 1;
    throw new RuntimeException('contract frame_names');
}

function contract_outer(): never
{
    $GLOBALS['outer_line'] = __LINE__ + 1;
    contract_inner();
}

function contract_fail(string $message): never
{
    throw new RuntimeException($message);
}

/**
 * Runs the web app of web.php with php -S and sends one request to it.
 *
 * @param  array<string, string>  $headers
 */
function web_request(string $scenario, array $headers, string $body = ''): void
{
    with_state_folder(static fn(string $folder) => web_request_with_state($folder, $scenario, $headers, $body));
}

/**
 * @param  array<string, string>  $headers
 */
function web_request_with_state(string $folder, string $scenario, array $headers, string $body): void
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
    fclose($socket);
    $env = getenv() + ['CONTRACT_SCENARIO' => $scenario, 'CONTRACT_STATE_FOLDER' => $folder];
    $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/web.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
    for ($i = 0; $i < 50; $i++) {
        $probe = @fsockopen('127.0.0.1', $port);
        if ($probe !== false) {
            fclose($probe);
            break;
        }
        usleep(50_000);
    }
    $lines = [];
    foreach ($headers as $name => $value) {
        $lines[] = $name . ': ' . $value;
    }
    $context = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $lines), 'content' => $body, 'ignore_errors' => true]]);
    $answer = @fopen('http://127.0.0.1:' . $port . '/checkout/77?coupon=summer', 'r', false, $context);
    $status = $answer === false ? '' : (stream_get_meta_data($answer)['wrapper_data'][0] ?? '');
    usleep(500_000);
    proc_terminate($process);
    proc_close($process);
    // The app throws, so the answer is 500.
    if (! str_contains($status, ' 500 ')) {
        throw new RuntimeException('The web app did not answer 500: ' . $status);
    }
}

$pausedSteps = static function () use (&$output): void {
    $client = client();
    send($client, 'outage first');
    $started = hrtime(true);
    send($client, 'outage paused 1', 'outage paused 2', 'outage paused 3');
    $output['paused_ms'] = intdiv(hrtime(true) - $started, 1_000_000);
};

$recoverySteps = static function (): void {
    $client = client();
    send($client, 'outage first', 'outage paused 1');
    wait_for_the_pause();
    send($client, 'outage back 1', 'outage back 2', 'outage back 3');
};

$scenarios = [
    'exception_basic' => static function () use (&$output): void {
        set_exception_handler(static function (): void {
            done(['ok' => true]);
            exit(0);
        });
        client();
        contract_fail('contract exception_basic');
    },
    'handled_exception' => static function (): void {
        $client = client();
        try {
            contract_fail('contract handled_exception');
        } catch (RuntimeException $error) {
            $client->captureException($error);
        }
        $client->flush();
    },
    'frame_names' => static function () use (&$output): void {
        $client = client();
        try {
            contract_outer();
        } catch (RuntimeException $error) {
            $client->captureException($error);
        }
        $client->flush();
        $output['expect'] = ['frames' => [
            ['function' => 'contract_inner', 'line' => $GLOBALS['inner_line']],
            ['function' => 'contract_outer', 'line' => $GLOBALS['outer_line']],
        ]];
    },
    'exception_chain' => static function (): void {
        $client = client();
        $client->captureException(new LogicException('outer', 0, new RuntimeException('inner')));
        $client->flush();
    },
    'exception_chain_source' => static function () use (&$output): void {
        $client = client();
        $client->captureException(new LogicException('chain_source one', 0, new RuntimeException('chain_source one cause')));
        $client->captureException(new LogicException('chain_source two', 0, new RuntimeException('chain_source two middle', 0, new InvalidArgumentException('chain_source two root'))));
        $client->captureException(new RuntimeException('chain_source alone'));
        $client->flush();
        $output['expect'] = ['chains' => [
            ['message' => 'chain_source one', 'sources' => ['previous']],
            ['message' => 'chain_source two', 'sources' => ['previous', 'previous']],
            ['message' => 'chain_source alone', 'sources' => []],
        ]];
    },
    'message_template' => static function (): void {
        $client = client();
        $client->captureMessage('Order {order} failed', Level::Error, ['order' => 42]);
        $client->flush();
    },
    'log_levels' => static function (): void {
        $client = client();
        foreach (Level::cases() as $level) {
            $client->captureMessage('A ' . $level->value . ' message', $level);
        }
        $client->flush();
    },
    'release_environment' => static function (): void {
        $client = client();
        $client->captureMessage('Release check');
        $client->flush();
    },
    'user_default' => static function (): void {
        // The app did not choose the fields of an object, so only its id goes out.
        $client = client();
        $client->getScope()->setUser((object) ['id' => 42, 'email' => 'ana@example.com', 'name' => 'Ana']);
        $client->captureMessage('User check');
        $client->flush();
    },
    'user_opt_in' => static function (): void {
        $client = client();
        $client->getScope()->setUser(['id' => 42, 'email' => 'ana@example.com']);
        $client->captureMessage('User check');
        $client->flush();
    },
    'request_allow_list' => static function (): void {
        web_request('request_allow_list', [
            'Authorization' => 'Bearer secret-auth-token',
            'Cookie' => 'session=session-secret-cookie',
            'X-Custom' => 'custom',
            'Accept' => 'text/html',
            'User-Agent' => 'contract',
            'Content-Type' => 'application/json',
        ], '{"name":"Ana"}');
    },
    'pii_server_scrub' => static function (): void {
        web_request('pii_server_scrub', [
            'Authorization' => 'Bearer secret-auth-token',
            'Cookie' => 'session=session-secret-cookie',
            'Content-Type' => 'application/json',
        ], '{"email":"ana@example.com","password":"hunter2-secret"}');
    },
    'breadcrumbs_context' => static function (): void {
        $client = client();
        $client->addBreadcrumb('first step', 'app');
        usleep(2000);
        $client->addBreadcrumb('second step', 'app');
        $client->configureScope(static function (Scope $scope): void {
            $scope->setTag('contract', 'yes')->setContext('order', ['id' => 7]);
        });
        $client->captureMessage('Breadcrumbs check');
        $client->flush();
    },
    'fingerprint_override' => static function (): void {
        $client = client();
        $client->getScope()->setFingerprint(['contract-group']);
        $client->captureException(new RuntimeException('first'));
        $client->captureException(new LogicException('second'));
        $client->flush();
    },
    'dedupe' => static function (): void {
        $client = client();
        $last = null;
        for ($i = 0; $i < 10; $i++) {
            try {
                contract_fail('contract dedupe');
            } catch (RuntimeException $error) {
                $client->captureException($error);
                $last = $error;
            }
        }
        $client->captureException($last);
        $client->flush();
    },
    'batching' => static function (): void {
        $client = client();
        foreach ([1, 2, 3] as $n) {
            $client->captureMessage('Item ' . $n);
        }
        $client->flush();
    },
    'gzip' => static function (): void {
        $client = client();
        $client->getScope()->setExtra('text', str_repeat('x', 1000))->setExtra('more', str_repeat('y', 1000));
        $client->captureMessage('Large');
        $client->flush();
    },
    'rate_limit' => static function (): void {
        $client = client();
        foreach ([1, 2, 3, 4] as $n) {
            $client->captureMessage('Limited ' . $n);
            $client->flush();
        }
    },
    'unsupported_type' => static function (): void {
        $client = client();
        foreach ([1, 2] as $n) {
            $client->captureMessage('Unsupported ' . $n);
            $client->flush();
        }
    },
    'unsupported_type_legacy_header' => static function (): void {
        $client = client();
        foreach ([1, 2] as $n) {
            $client->captureMessage('Unsupported ' . $n);
            $client->flush();
        }
    },
    'protocol_header' => static function (): void {
        $client = client();
        $client->captureMessage('Protocol check');
        $client->flush();
    },
    'invalid_key' => static function () use (&$output): void {
        $errors = 0;
        $client = client([
            'key' => getenv('MOTHTRAP_DISABLED_SERVER_KEY'),
            'logger' => static function () use (&$errors): void {
                $errors++;
            },
        ]);
        foreach ([1, 2, 3] as $n) {
            $client->captureMessage('Disabled ' . $n);
            $client->flush();
        }
        $output['sdk_errors'] = $errors;
    },
    'too_large' => static function (): void {
        $client = client();
        foreach ([1, 2, 3, 4] as $n) {
            $client->withScope(static function (Scope $scope) use ($client, $n): void {
                $scope->setExtra('a', str_repeat('a', 1000))->setExtra('b', str_repeat('b', 1000))->setExtra('c', str_repeat('c', 1000));
                $client->captureMessage('Large ' . $n);
            });
        }
        $client->flush();
    },
    'payload_budget' => static function (): void {
        $client = client();
        $deep = 'leaf';
        for ($i = 0; $i < 20; $i++) {
            $deep = ['level' . $i => $deep];
        }
        $wide = [];
        for ($i = 0; $i < 2000; $i++) {
            $wide['key' . $i] = str_repeat('v', 2000);
        }
        $client->getScope()->setExtra('deep', $deep)->setExtra('wide', $wide)->setExtra('long', str_repeat('x', 1_000_000))->setExtra('list', range(1, 10_000));
        $client->captureMessage('Budget');
        $client->flush();
    },
    'fatal_error' => static function (): void {
        with_state_folder(static function (string $folder): void {
            $process = proc_open([PHP_BINARY, '-d', 'memory_limit=32M', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=', __DIR__ . '/fatal.php', $folder], [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
            $log = (string) stream_get_contents($pipes[2]);
            $code = proc_close($process);
            if ($code !== 255 || ! str_contains($log, 'Allowed memory size')) {
                throw new RuntimeException('The process did not end with a memory error: ' . $code . ' ' . $log);
            }
        });
    },
    'sdk_never_throws' => static function () use (&$output): void {
        $cases = [];
        foreach (['down' => getenv('MOTHTRAP_DOWN_URL'), 'slow' => getenv('MOTHTRAP_URL'), 'html' => getenv('MOTHTRAP_URL')] as $name => $url) {
            $start = microtime(true);
            $ok = true;
            try {
                $client = new Client(new Options(['url' => $url, 'key' => getenv('MOTHTRAP_SERVER_KEY'), 'mode' => 'request', 'state_store' => new MemoryStateStore(), 'logger' => static function (): void {}]));
                $client->captureMessage('Never throws ' . $name);
                $client->flush();
            } catch (Throwable) {
                $ok = false;
            }
            $cases[] = ['name' => $name, 'ms' => (int) round((microtime(true) - $start) * 1000), 'ok' => $ok];
        }
        $output['timeout_ms'] = 2000;
        $output['cases'] = $cases;
    },
    'outage_pause' => $pausedSteps,
    'outage_proxy_error' => $pausedSteps,
    'outage_probe' => static function (): void {
        $client = client();
        send($client, 'outage first');
        wait_for_the_pause();
        send($client, 'outage probe', 'outage paused 1', 'outage paused 2');
    },
    'outage_recovery' => $recoverySteps,
    'outage_html_answer' => $recoverySteps,
    'outage_redirect' => $recoverySteps,
    'outage_key_refused' => $recoverySteps,
    'outage_large_answer' => $recoverySteps,
    'outage_retry_after' => $recoverySteps,
    'outage_foreign_refusal' => static function (): void {
        $client = client();
        send($client, 'outage first', 'outage paused 1');
        wait_for_the_pause();
        send($client, 'outage probe', 'outage paused 2');
        wait_for_the_pause();
        send($client, 'outage back');
    },
    'outage_shared_pause' => static function () use (&$output): void {
        $numbers = range(1, 4);
        with_state_folder(static function (string $folder) use ($numbers): void {
            send_from_processes($folder, 'outage first');
            send_from_processes($folder, ...array_map(static fn(int $n): string => 'outage paused ' . $n, $numbers));
            wait_for_the_pause();
            send_from_processes($folder, ...array_map(static fn(int $n): string => 'outage probe ' . $n, $numbers));
            wait_for_the_pause();
            send_from_processes($folder, 'outage back');
        });
        $output['processes'] = count($numbers);
    },
    'outage_shared_process' => static function () use ($argv): void {
        send(client(['state_store' => new FileStateStore($argv[2])]), $argv[3]);
    },
    'app_path_single_send' => static function (): void {
        send(client(), 'Send me one time');
    },
    'app_path_time_limit' => static function () use (&$output): void {
        $output = capture_many(150) + $output;
    },
    'app_path_split_limit' => static function () use (&$output): void {
        $output = capture_many(10) + $output;
    },
    'app_path_slow_server' => $pausedSteps,
];

if (! isset($scenarios[$scenario])) {
    fwrite(STDERR, "Unknown scenario: {$scenario}\n");
    exit(2);
}
$scenarios[$scenario]();
done($output);
