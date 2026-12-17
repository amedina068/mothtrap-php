<?php

declare(strict_types=1);

namespace Rustybar\Http;

/**
 * Sends with the PHP HTTP stream wrapper. The transport uses it when ext-curl
 * is not loaded. The stream wrapper has one timeout for the read. The total
 * time can be longer than the timeout when the server sends very slowly.
 */
final class StreamClient implements HttpClientInterface
{
    public function post(string $url, #[\SensitiveParameter] array $headers, string $body, float $timeout, float $connectTimeout): HttpResponse
    {
        // The stream wrappers also open files. Only HTTP and HTTPS (audit P7).
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new NetworkException('The URL must start with https:// or http://.');
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $lines[] = 'Content-Length: ' . strlen($body);
        $lines[] = 'Connection: close';
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $lines),
                'content' => $body,
                'timeout' => $timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
                'protocol_version' => 1.1,
            ],
        ]);
        $previous = ini_set('default_socket_timeout', (string) max(1, (int) ceil($connectTimeout)));
        try {
            $handle = @fopen($url, 'r', false, $context);
            if ($handle === false) {
                $error = error_get_last();
                throw new NetworkException($error['message'] ?? 'The request failed.');
            }
            $meta = stream_get_meta_data($handle);
            $result = stream_get_contents($handle);
            $timedOut = stream_get_meta_data($handle)['timed_out'];
            fclose($handle);
        } finally {
            if ($previous !== false) {
                ini_set('default_socket_timeout', $previous);
            }
        }
        if ($result === false || $timedOut) {
            throw new NetworkException('The read of the answer failed or timed out.');
        }
        $responseHeaders = is_array($meta['wrapper_data'] ?? null) ? $meta['wrapper_data'] : [];
        $status = 0;
        $received = [];
        foreach ($responseHeaders as $line) {
            if (! is_string($line)) {
                continue;
            }
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
                $status = (int) $match[1];
                $received = [];

                continue;
            }
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $received[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }

        return new HttpResponse($status, $received, $result);
    }
}
