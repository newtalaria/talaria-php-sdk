<?php

declare(strict_types=1);

namespace Talaria\Analytics;

/** Optional: return the decoded 2xx body of /v1/analytics. */
interface ResponseAnalyticsTransportInterface
{
    /**
     * @param list<AnalyticsEvent> $events
     * @return array<string, mixed>|null
     */
    public function sendBatchForResponse(array $events): ?array;
}
