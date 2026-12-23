<?php

declare(strict_types=1);

// A server for HttpClientLimitsTest that can break the rules of HTTP. The path
// of the request selects the answer. It serves one connection at a time.

$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    exit(1);
}
echo stream_socket_get_name($server, false), "\n";
$paths = [];

while (true) {
    $connection = @stream_socket_accept($server, 60);
    if ($connection === false) {
        exit(0);
    }
    $request = '';
    while (! str_contains($request, "\r\n\r\n{}") && ($chunk = fread($connection, 8192)) !== '' && $chunk !== false) {
        $request .= $chunk;
    }
    $path = explode(' ', $request)[1] ?? '/';
    $paths[] = $path;
    $write = static fn(string $text): bool => @fwrite($connection, $text) === strlen($text);
    $ok = "HTTP/1.1 202 Accepted\r\nContent-Type: application/json\r\n";
    if ($path === '/slow-headers') {
        $write($ok . 'X-Slow: ');
        for ($i = 0; $i < 60 && $write('x'); $i++) {
            usleep(100_000);
        }
    } elseif ($path === '/endless-headers') {
        $write($ok);
        for ($i = 0; $i < 200_000 && $write('X-Header-' . $i . ': ' . str_repeat('x', 1000) . "\r\n"); $i++);
    } elseif ($path === '/endless-body') {
        $write($ok . "\r\n");
        for ($i = 0; $i < 200_000 && $write(str_repeat('x', 1024)); $i++);
    } elseif ($path === '/endless-chunks') {
        $write($ok . "Transfer-Encoding: chunked\r\n\r\n");
        for ($i = 0; $i < 2_000_000 && $write("1\r\nx\r\n"); $i++);
    } elseif ($path === '/redirect') {
        $write("HTTP/1.1 307 Temporary Redirect\r\nLocation: /target\r\nContent-Length: 0\r\n\r\n");
    } elseif ($path === '/early') {
        $write("HTTP/1.1 100 Continue\r\n\r\n" . $ok . "Transfer-Encoding: chunked\r\n\r\n4;note=1\r\n{\"it\r\n");
        usleep(50_000);
        $write("8\r\nems\":[]}\r\n0\r\n\r\n");
    } elseif ($path === '/garbage') {
        $write("SSH-2.0-OpenSSH_9.9\r\n\r\n");
    } elseif ($path === '/paths') {
        $body = (string) json_encode($paths);
        $write($ok . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body);
    }
    fclose($connection);
}
