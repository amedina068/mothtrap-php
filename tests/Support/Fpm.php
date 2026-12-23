<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Support;

use RuntimeException;

/**
 * Runs PHP-FPM with its default settings and one worker, and sends requests
 * to it with FastCGI. The web server of a real app writes the error stream of
 * a request to its error log. All other lines of a worker go nowhere, because
 * the default of catch_workers_output is "no".
 */
final class Fpm
{
    private const STDOUT = 6;

    private const STDERR = 7;

    private const END = 3;

    /**
     * @param  resource  $process
     */
    private function __construct(private $process, private readonly string $socket) {}

    /**
     * Finds the PHP-FPM of this PHP version.
     */
    public static function binary(): ?string
    {
        $version = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        foreach (['/usr/sbin/php-fpm' . $version, PHP_BINDIR . '/php-fpm', dirname(PHP_BINDIR) . '/sbin/php-fpm', '/usr/bin/php-fpm', '/usr/bin/php-fpm-legacy'] as $path) {
            if (is_executable($path) && str_contains((string) shell_exec(escapeshellarg($path) . ' -n -v 2>&1'), 'PHP ' . PHP_VERSION . ' ')) {
                return $path;
            }
        }

        return null;
    }

    public static function start(string $binary, string $folder): self
    {
        $socket = $folder . '/fpm.sock';
        file_put_contents($folder . '/fpm.conf', "[global]\nerror_log = {$folder}/fpm.log\n[www]\nlisten = {$socket}\npm = static\npm.max_children = 1\n");
        // -n reads no php.ini, so error_log has its default: not set. The
        // default state store uses the temporary folder.
        $process = proc_open([$binary, '-n', '-d', 'sys_temp_dir=' . $folder, '-F', '-y', $folder . '/fpm.conf'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', $folder . '/fpm.stderr', 'w']], $pipes);
        if (! is_resource($process)) {
            throw new RuntimeException('PHP-FPM did not start.');
        }
        for ($try = 0; $try < 200 && ! file_exists($socket); $try++) {
            usleep(50_000);
        }

        return new self($process, $socket);
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
    }

    /**
     * @param  array<string, string>  $params
     * @return array{body: string, log: string} The page, and the text for the error log of the web server.
     */
    public function get(string $script, string $query, array $params = []): array
    {
        $connection = stream_socket_client('unix://' . $this->socket, $code, $message, 10);
        if ($connection === false) {
            throw new RuntimeException('No connection to PHP-FPM: ' . $message);
        }
        $body = '';
        foreach ($params + ['SCRIPT_FILENAME' => $script, 'REQUEST_METHOD' => 'GET', 'QUERY_STRING' => $query] as $name => $value) {
            $body .= pack('NN', strlen($name) | 0x80000000, strlen($value) | 0x80000000) . $name . $value;
        }
        fwrite($connection, self::record(1, pack('nCx5', 1, 0)) . self::record(4, $body) . self::record(4, '') . self::record(5, ''));
        $streams = [self::STDOUT => '', self::STDERR => ''];
        while (strlen($head = (string) stream_get_contents($connection, 8)) === 8) {
            /** @var array{type: int, length: int, padding: int} $record */
            $record = unpack('Cversion/Ctype/nid/nlength/Cpadding/Cnone', $head);
            $size = $record['length'] + $record['padding'];
            $text = $size === 0 ? '' : (string) stream_get_contents($connection, $size);
            if ($record['type'] === self::END) {
                break;
            }
            $streams[$record['type']] = ($streams[$record['type']] ?? '') . substr($text, 0, $record['length']);
        }
        fclose($connection);

        return ['body' => explode("\r\n\r\n", $streams[self::STDOUT], 2)[1] ?? '', 'log' => $streams[self::STDERR]];
    }

    private static function record(int $type, string $body): string
    {
        return pack('CCnnCx', 1, $type, 1, strlen($body), 0) . $body;
    }
}
