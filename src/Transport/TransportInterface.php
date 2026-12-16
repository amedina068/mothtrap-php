<?php

declare(strict_types=1);

namespace Rustybar\Transport;

interface TransportInterface
{
    /**
     * Sends items to the server. It never throws.
     *
     * @param  list<array{type: string, id: string, data: array<mixed>}>  $items
     * @param  array<string, mixed>  $sdk  The sdk object of the batch.
     * @return list<SendResult> One result for each request that the transport made.
     */
    public function send(array $items, array $sdk): array;
}
