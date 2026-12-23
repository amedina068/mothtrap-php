<?php

declare(strict_types=1);

namespace Mothtrap\Http;

final class HttpResponse
{
    /**
     * The clients read at most this many bytes of a body (audit P12). Then
     * they close the connection.
     */
    public const MAX_BODY_BYTES = 64 * 1024;

    /** @var array<string, string> */
    public readonly array $headers;

    /**
     * @param  array<string, string>  $headers  The names can have any case.
     * @param  bool  $truncated  True when the server sent more than MAX_BODY_BYTES.
     */
    public function __construct(
        public readonly int $status,
        array $headers = [],
        public readonly string $body = '',
        public readonly bool $truncated = false,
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
     * The JSON object of the body, or null. A body that is too large is not
     * an answer of Mothtrap.
     *
     * @return array<string, mixed>|null
     */
    public function json(): ?array
    {
        $decoded = $this->truncated ? null : json_decode($this->body, true);
        if (! is_array($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
