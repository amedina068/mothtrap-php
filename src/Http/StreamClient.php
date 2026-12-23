<?php

declare(strict_types=1);

namespace Mothtrap\Http;

use Mothtrap\Time;

/**
 * Sends with a PHP stream socket. The transport uses it when ext-curl is not
 * loaded.
 *
 * It does not use the HTTP wrapper of PHP. The wrapper has a timeout for each
 * read only, so a server that sends one byte each second holds the app with
 * no limit, and the wrapper has no size limit for the headers. This client has
 * one time limit for the whole request, a size limit for the headers and the
 * body, and it does not follow a redirect.
 *
 * PHP has no time limit for the lookup of a host name. If the DNS server does
 * not answer, the lookup uses the time limits of /etc/resolv.conf, by default
 * 10 seconds for one DNS server. ext-curl does not have this problem.
 */
final class StreamClient implements HttpClientInterface
{
    public const MAX_HEADER_BYTES = 32 * 1024;

    private const READ_BYTES = 8192;

    public function post(string $url, #[\SensitiveParameter] array $headers, string $body, float $timeout, float $connectTimeout): HttpResponse
    {
        $deadline = Time::ticks() + $timeout;
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        // Only HTTP and HTTPS (audit P7).
        if (! is_array($parts) || ! isset($parts['host']) || ($scheme !== 'http' && $scheme !== 'https')) {
            throw new NetworkException('The URL must start with https:// or http://.');
        }
        $host = $parts['host'];
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $context = stream_context_create(['ssl' => ['peer_name' => trim($host, '[]'), 'verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false]]);

        $socket = @stream_socket_client('tcp://' . $host . ':' . $port, $code, $error, max(0.001, min($connectTimeout, $timeout)), STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new NetworkException('Cannot connect to ' . $host . ': ' . ($error !== '' ? $error : 'the lookup of the host name failed') . '.');
        }
        try {
            stream_set_blocking($socket, false);
            if ($scheme === 'https') {
                $this->startTls($socket, $deadline);
            }
            $this->write($socket, $this->request($parts, $headers, $body), $deadline);

            return $this->read($socket, $deadline);
        } finally {
            fclose($socket);
        }
    }

    /**
     * @param  array{host: string, port?: int, path?: string, query?: string, ...<string, mixed>}  $url
     * @param  array<string, string>  $headers
     */
    private function request(array $url, #[\SensitiveParameter] array $headers, string $body): string
    {
        $target = ($url['path'] ?? '/') . (isset($url['query']) ? '?' . $url['query'] : '');
        $headers = ['Host' => $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '')] + $headers
            + ['Content-Length' => (string) strlen($body), 'Connection' => 'close'];
        $lines = ['POST ' . $target . ' HTTP/1.1'];
        foreach ($headers as $name => $value) {
            // A line break in a value starts a new header.
            $lines[] = $name . ': ' . str_replace(["\r", "\n"], '', $value);
        }

        return implode("\r\n", $lines) . "\r\n\r\n" . $body;
    }

    /**
     * @param  resource  $socket
     */
    private function startTls($socket, float $deadline): void
    {
        while (true) {
            $done = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
            if ($done === true) {
                return;
            }
            if ($done === false) {
                throw new NetworkException('The TLS connection failed: ' . (error_get_last()['message'] ?? 'no cause') . '.');
            }
            $this->wait($socket, $deadline, false);
        }
    }

    /**
     * @param  resource  $socket
     */
    private function write($socket, #[\SensitiveParameter] string $request, float $deadline): void
    {
        $length = strlen($request);
        for ($sent = 0; $sent < $length;) {
            $this->wait($socket, $deadline, true);
            $count = @fwrite($socket, substr($request, $sent, 64 * 1024));
            if ($count === false || feof($socket)) {
                // The server can answer before it has the whole body, for
                // example with 413. read() reads that answer, or throws.
                return;
            }
            $sent += $count;
        }
    }

    /**
     * @param  resource  $socket
     */
    private function read($socket, float $deadline): HttpResponse
    {
        $data = '';
        while (true) {
            while (($end = strpos($data, "\r\n\r\n")) === false) {
                if (strlen($data) > self::MAX_HEADER_BYTES) {
                    throw new NetworkException('The headers of the answer are too large.');
                }
                $chunk = $this->readSome($socket, $deadline);
                if ($chunk === null) {
                    throw new NetworkException('The server closed the connection with no answer.');
                }
                $data .= $chunk;
            }
            [$status, $headers] = $this->parseHead(substr($data, 0, $end));
            $data = substr($data, $end + 4);
            // 100 Continue and 103 Early Hints come before the answer.
            if ($status >= 200) {
                break;
            }
        }

        $chunked = strtolower($headers['transfer-encoding'] ?? '') === 'chunked';
        $length = isset($headers['content-length']) && preg_match('/^\d{1,15}$/D', $headers['content-length']) === 1 ? (int) $headers['content-length'] : PHP_INT_MAX;
        while (true) {
            [$result, $complete] = $chunked ? self::decodeChunks($data) : [substr($data, 0, $length), strlen($data) >= $length];
            // Very small chunks have more bytes for their sizes than for the body.
            $truncated = strlen($result) > HttpResponse::MAX_BODY_BYTES || (! $complete && strlen($data) > 4 * HttpResponse::MAX_BODY_BYTES);
            if ($complete || $truncated) {
                break;
            }
            $chunk = $this->readSome($socket, $deadline);
            if ($chunk === null) {
                break;
            }
            $data .= $chunk;
        }

        return new HttpResponse($status, $headers, substr($result, 0, HttpResponse::MAX_BODY_BYTES), $truncated);
    }

    /**
     * @return array{0: int, 1: array<string, string>}
     */
    private function parseHead(string $head): array
    {
        $lines = explode("\r\n", $head);
        if (preg_match('#^HTTP/\d(?:\.\d)? (\d{3})(?: |$)#', $lines[0], $match) !== 1) {
            throw new NetworkException('The answer is not HTTP.');
        }
        $headers = [];
        foreach (array_slice($lines, 1) as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }

        return [(int) $match[1], $headers];
    }

    /**
     * @return array{0: string, 1: bool} The decoded body, and true when the last chunk is there.
     */
    private static function decodeChunks(string $data): array
    {
        $body = '';
        $position = 0;
        while (($end = strpos($data, "\r\n", $position)) !== false) {
            $size = strtolower(trim(explode(';', substr($data, $position, $end - $position), 2)[0]));
            if (preg_match('/^[0-9a-f]{1,8}$/D', $size) !== 1) {
                return [$body, true];
            }
            $size = (int) hexdec($size);
            if ($size === 0) {
                return [$body, true];
            }
            $body .= substr($data, $end + 2, $size);
            $position = $end + 2 + $size + 2;
            if ($position > strlen($data)) {
                break;
            }
        }

        return [$body, false];
    }

    /**
     * Reads the next bytes. Returns null when the server closed the connection.
     *
     * @param  resource  $socket
     */
    private function readSome($socket, float $deadline): ?string
    {
        while (true) {
            // TLS can hold bytes that stream_select() does not see. So read first.
            $chunk = @fread($socket, self::READ_BYTES);
            if ($chunk !== false && $chunk !== '') {
                // The time limit also applies to a server that never stops.
                $this->left($deadline);

                return $chunk;
            }
            if ($chunk === false || feof($socket)) {
                return null;
            }
            $this->wait($socket, $deadline, false);
        }
    }

    /**
     * Waits until the socket is ready, and never longer than the time limit.
     *
     * @param  resource  $socket
     */
    private function wait($socket, float $deadline, bool $toWrite): void
    {
        $left = $this->left($deadline);
        $read = $toWrite ? [] : [$socket];
        $write = $toWrite ? [$socket] : [];
        $except = [];
        // A signal can stop stream_select(). The caller then tries again.
        @stream_select($read, $write, $except, (int) $left, (int) (($left - floor($left)) * 1_000_000));
        $this->left($deadline);
    }

    private function left(float $deadline): float
    {
        $left = $deadline - Time::ticks();
        if ($left <= 0) {
            throw new NetworkException('The request took more time than its limit.');
        }

        return $left;
    }
}
