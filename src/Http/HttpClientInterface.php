<?php

declare(strict_types=1);

namespace Mothtrap\Http;

interface HttpClientInterface
{
    /**
     * Sends one POST request.
     *
     * @param  array<string, string>  $headers
     *
     * @throws NetworkException when no answer arrived (connection error or timeout).
     */
    public function post(string $url, #[\SensitiveParameter] array $headers, string $body, float $timeout, float $connectTimeout): HttpResponse;
}
