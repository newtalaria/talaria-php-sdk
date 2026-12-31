<?php

declare(strict_types=1);

namespace Talaria\Transport;

use Talaria\Event;

/**
 * Optional transport capability: return the decoded 2xx body so the queue
 * can see items refused inside a 200. Transports without it keep the old
 * behaviour (a 2xx is a success).
 */
interface ResponseTransportInterface
{
    /**
     * @param list<Event> $events
     * @return array<string, mixed>|null
     */
    public function sendBatchForResponse(array $events): ?array;
}
