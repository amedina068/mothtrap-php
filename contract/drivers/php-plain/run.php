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

$scenario = $argv[1] ?? '';
$output = ['ok' => true];

function done(array $output): void
{
    echo json_encode($output, JSON_UNESCAPED_SLASHES) . "\n";
}

/**
 * @param  array<string, mixed>  $options
 */
function client(array $options = []): Client
{
    return Mothtrap::init($options + ['mode' => 'worker', 'key' => getenv('MOTHTRAP_SERVER_KEY')]);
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
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
    fclose($socket);
    $env = getenv() + ['CONTRACT_SCENARIO' => $scenario];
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
    @file_get_contents('http://127.0.0.1:' . $port . '/checkout/77?coupon=summer', false, $context);
    usleep(500_000);
    proc_terminate($process);
    proc_close($process);
}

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
        $client = client();
        $client->getScope()->setUser(['id' => 42, 'email' => 'ana@example.com', 'name' => 'Ana']);
        $client->captureMessage('User check');
        $client->flush();
    },
    'user_opt_in' => static function (): void {
        $client = client(['send_user_email' => true]);
        $client->getScope()->setUser(['id' => 42, 'email' => 'ana@example.com', 'name' => 'Ana']);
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
    'idempotent_retry' => static function (): void {
        $client = client();
        $client->captureMessage('Retry me');
        $client->flush();
    },
    'retry_5xx' => static function (): void {
        $client = client();
        $client->captureMessage('Retry me');
        $client->flush();
    },
    'retry_after' => static function (): void {
        $client = client();
        $client->captureMessage('Retry me later');
        $client->flush();
    },
    'retry_limit' => static function (): void {
        $client = client(['logger' => static function (): void {}]);
        $client->captureMessage('Never accepted');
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
        $script = __DIR__ . '/fatal.php';
        $process = proc_open([PHP_BINARY, '-d', 'memory_limit=32M', '-d', 'display_errors=0', $script], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        proc_close($process);
    },
    'sdk_never_throws' => static function () use (&$output): void {
        $cases = [];
        foreach (['down' => getenv('MOTHTRAP_DOWN_URL'), 'slow' => getenv('MOTHTRAP_URL'), 'html' => getenv('MOTHTRAP_URL')] as $name => $url) {
            $start = microtime(true);
            $ok = true;
            try {
                $client = new Client(new Options(['url' => $url, 'key' => getenv('MOTHTRAP_SERVER_KEY'), 'mode' => 'request', 'logger' => static function (): void {}]));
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
];

if (! isset($scenarios[$scenario])) {
    fwrite(STDERR, "Unknown scenario: {$scenario}\n");
    exit(2);
}
$scenarios[$scenario]();
done($output);
