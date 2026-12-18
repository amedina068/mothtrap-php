<?php

declare(strict_types=1);

namespace Mothtrap\Http;

final class HttpResponse
{
    /** The clients keep at most this many bytes of a body (audit P12). */
    public const MAX_BODY_BYTES = 64 * 1024;

    /** @var array<string, string> */
    public readonly array $headers;

    /**
     * @param  array<string, string>  $headers  The names can have any case.
     */
    public function __construct(
        public readonly int $status,
        array $headers = [],
        public readonly string $body = '',
    ) {
        $lower = [];
        foreach ($headers as $name => $value) {
            $lower[strtolower($name)] = $value;
        }
        $this->headers = $lower;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function json(): ?array
    {
        $decoded = json_decode($this->body, true);
        if (! is_array($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
