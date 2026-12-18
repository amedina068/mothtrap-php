<?php

declare(strict_types=1);

namespace Mothtrap\Http;

/**
 * Sends with ext-curl.
 */
final class CurlClient implements HttpClientInterface
{
    public function post(string $url, #[\SensitiveParameter] array $headers, string $body, float $timeout, float $connectTimeout): HttpResponse
    {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new NetworkException('curl_init failed.');
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $lines[] = 'Expect:';
        $received = [];
        $result = '';
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            // Keep the first 64 KiB of the body and drop the rest (audit P12).
            CURLOPT_WRITEFUNCTION => static function ($curl, string $data) use (&$result): int {
                $room = HttpResponse::MAX_BODY_BYTES - strlen($result);
                if ($room > 0) {
                    $result .= substr($data, 0, $room);
                }

                return strlen($data);
            },
            CURLOPT_NOSIGNAL => true,
            CURLOPT_TIMEOUT_MS => max(1, (int) round($timeout * 1000)),
            CURLOPT_CONNECTTIMEOUT_MS => max(1, (int) round($connectTimeout * 1000)),
            CURLOPT_FOLLOWLOCATION => false,
            // Only HTTP and HTTPS (audit P7).
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$received): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $received[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        if (curl_exec($handle) === false) {
            $error = curl_error($handle);
            throw new NetworkException($error !== '' ? $error : 'The request failed.');
        }
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        /** @var array<string, string> $received */
        return new HttpResponse($status, $received, $result);
    }
}
