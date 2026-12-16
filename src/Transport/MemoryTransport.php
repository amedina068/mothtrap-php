<?php

declare(strict_types=1);

namespace Rustybar\Transport;

/**
 * Keeps the items in memory and sends nothing. Use it in the tests of an app.
 */
final class MemoryTransport implements TransportInterface
{
    /** @var list<array{sent_at: string, sdk: array<string, mixed>, items: list<array{type: string, id: string, data: array<mixed>}>}> */
    public array $batches = [];

    public function send(array $items, array $sdk): array
    {
        $this->batches[] = ['sent_at' => \Rustybar\Time::format(microtime(true)), 'sdk' => $sdk, 'items' => $items];
        $ids = array_map(static fn(array $item): string => $item['id'], $items);

        return [new SendResult(
            202,
            items: array_map(static fn(string $id): array => ['id' => $id, 'status' => 'accepted'], $ids),
            ids: $ids,
        )];
    }

    /**
     * @return list<array<mixed>>
     */
    public function events(): array
    {
        $events = [];
        foreach ($this->batches as $batch) {
            foreach ($batch['items'] as $item) {
                if ($item['type'] === 'event') {
                    $events[] = $item['data'];
                }
            }
        }

        return $events;
    }

    public function reset(): void
    {
        $this->batches = [];
    }
}
