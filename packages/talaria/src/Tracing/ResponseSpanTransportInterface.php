<?php

declare(strict_types=1);

namespace Talaria\Tracing;

/** Optional: return the decoded 2xx body of /v1/spans. */
interface ResponseSpanTransportInterface
{
    /**
     * @param list<Span> $spans
     * @return array<string, mixed>|null
     */
    public function sendBatchForResponse(array $spans): ?array;
}
