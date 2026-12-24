<?php

declare(strict_types=1);

namespace Mothtrap\Http;

use Mothtrap\Sapi;

/**
 * Sends with ext-curl.
 *
 * curl looks up the host name in a thread. The connect timeout stops the
 * wait for this thread. But when curl frees the handle, it waits until the
 * thread ends, for example 10 seconds when the DNS server does not answer.
 * CURLOPT_QUICK_EXIT stops this second wait. It needs PHP 8.3 and libcurl
 * 7.87. Without it, the client keeps the handle of a failed request. So the
 * transport can start the outage pause before the wait.
 *
 * In a web server, the handle stays until the end of the request. In the CLI,
 * the transport frees it as soon as the pause is saved, because the process
 * can fork. A child process has the handle but not the thread, so it waits
 * for the thread with no end.
 */
final class CurlClient implements HttpClientInterface
{
    /** The handle of a request that failed. The next request uses it again. */
    private ?\CurlHandle $kept = null;

    /**
     * @param  bool  $quickExit  Give false to act as PHP 8.2. Only the tests do this.
     */
    public function __construct(private readonly bool $quickExit = true) {}

    /**
     * False without ext-curl, and also when the host disables one of its
     * functions, for example curl_exec().
     */
    public static function isAvailable(): bool
    {
        $needed = ['curl_init', 'curl_setopt', 'curl_setopt_array', 'curl_exec', 'curl_getinfo', 'curl_error', 'curl_reset'];

        return array_filter($needed, 'function_exists') === $needed;
    }

    /**
     * Frees the handle of a failed request in a process that can fork. This
     * call can wait for the lookup of the host name.
     */
    public function releaseInCli(): void
    {
        if (Sapi::isCli()) {
            $this->kept = null;
        }
    }

    public function post(string $url, #[\SensitiveParameter] array $headers, string $body, float $timeout, float $connectTimeout): HttpResponse
    {
        $handle = $this->kept ?? curl_init();
        $this->kept = null;
        if ($handle === false || $url === '') {
            throw new NetworkException('curl_init failed.');
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $lines[] = 'Expect:';
        $received = [];
        $result = '';
        $truncated = false;
        curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            // Keep the first 64 KiB of the body (audit P12). Then the return
            // value 0 makes curl close the connection.
            CURLOPT_WRITEFUNCTION => static function ($curl, string $data) use (&$result, &$truncated): int {
                $room = HttpResponse::MAX_BODY_BYTES - strlen($result);
                $result .= substr($data, 0, $room);
                $truncated = strlen($data) > $room;

                return $truncated ? 0 : strlen($data);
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
        $option = $this->quickExit && defined('CURLOPT_QUICK_EXIT') ? constant('CURLOPT_QUICK_EXIT') : null;
        if (is_int($option)) {
            curl_setopt($handle, $option, 1);
        }
        if (curl_exec($handle) === false && ! $truncated) {
            $error = curl_error($handle);
            if (! is_int($option)) {
                // The reset frees the body and the headers of the request.
                curl_reset($handle);
                $this->kept = $handle;
            }
            throw new NetworkException($error !== '' ? $error : 'The request failed.');
        }
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        /** @var array<string, string> $received */
        return new HttpResponse($status, $received, $result, $truncated);
    }
}
