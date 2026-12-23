<?php

declare(strict_types=1);

namespace Mothtrap\Transport;

/**
 * The result of one batch request.
 */
final class SendResult
{
    /**
     * @param  int|null  $status  The HTTP status, or null when no answer arrived.
     * @param  string|null  $code  The error code of the answer, for example invalid_key.
     * @param  list<array<string, mixed>>  $items  The item results of a 202 or 422 answer.
     * @param  list<string>  $ids  The ids of the items in the request.
     * @param  string|null  $protocol  The protocol version of the server, from Mothtrap-Protocol or Rustybar-Protocol of a 202 or 422 answer.
     * @param  float  $seconds  The time of the request.
     */
    public function __construct(
        public readonly ?int $status,
        public readonly ?string $code = null,
        public readonly ?string $message = null,
        public readonly array $items = [],
        public readonly ?int $projectId = null,
        public readonly array $ids = [],
        public readonly int $attempts = 1,
        public readonly ?string $protocol = null,
        public readonly float $seconds = 0.0,
    ) {}

    public function accepted(): int
    {
        return count(array_filter($this->items, static fn(array $item): bool => ($item['status'] ?? null) === 'accepted'));
    }

    public function ok(): bool
    {
        return $this->status === 202;
    }
}
