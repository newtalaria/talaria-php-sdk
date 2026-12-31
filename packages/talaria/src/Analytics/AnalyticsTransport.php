<?php

declare(strict_types=1);

namespace Talaria\Analytics;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Talaria\Exception\TransportException;
use Talaria\Transport\IngestError;

/**
 * HTTP transport for /v1/analytics batch ingest.
 *
 * Uses a dedicated Guzzle client — never the app HTTP stack — so ingest is
 * not recorded as a child span of the traced request.
 */
final class AnalyticsTransport implements AnalyticsTransportInterface, ResponseAnalyticsTransportInterface
{
    private readonly ClientInterface $http;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly float $timeoutSeconds = 3.0,
        ?ClientInterface $http = null,
    ) {
        $this->http = $http ?? new GuzzleClient([
            'timeout' => $this->timeoutSeconds,
            'http_errors' => false,
        ]);
    }

    /**
     * @param list<AnalyticsEvent> $events
     */
    public function sendBatch(array $events): void
    {
        $this->sendBatchForResponse($events);
    }

    public function sendBatchForResponse(array $events): ?array
    {
        if ($events === []) {
            return null;
        }

        $payload = [
            'events' => array_map(
                static fn (AnalyticsEvent $event) => $event->toWire(),
                $events,
            ),
        ];

        $url = rtrim($this->baseUrl, '/') . '/v1/analytics';

        try {
            $response = $this->http->request('POST', $url, [
                'headers' => \Talaria\Transport\Bearer::headers($this->apiKey),
                'json' => $payload,
                'timeout' => $this->timeoutSeconds,
            ]);
        } catch (GuzzleException $e) {
            $status = null;
            $body = '';
            if ($e instanceof \GuzzleHttp\Exception\BadResponseException) {
                $response = $e->getResponse();
                $status = $response->getStatusCode();
                $body = (string) $response->getBody();
            }
            $parsed = IngestError::parse($body);
            $detail = self::formatErrorDetail($body, $parsed);
            $prefix = $status !== null
                ? "Talaria /v1/analytics failed: HTTP {$status}"
                : 'Talaria /v1/analytics failed: ' . $e->getMessage();
            throw new TransportException(
                $prefix . ($detail !== '' ? " — {$detail}" : ''),
                $status,
                previous: $e,
                retry: $parsed->retry,
                bodyMessage: $parsed->message,
                problemCode: $parsed->code,
                requestId: $parsed->requestId,
                reason: $parsed->reason,
                retryAfterSeconds: $parsed->retryAfterSeconds,
            );
        }

        $status = $response->getStatusCode();
        if ($status >= 200 && $status < 300) {
            return \Talaria\Transport\PartialFailure::decodeBody((string) $response->getBody());
        }

        $body = (string) $response->getBody();
        $parsed = IngestError::parse($body);
        $detail = self::formatErrorDetail($body, $parsed);

        throw new TransportException(
            "Talaria /v1/analytics failed: HTTP {$status}" . ($detail !== '' ? " — {$detail}" : ''),
            $status,
            retry: $parsed->retry,
            bodyMessage: $parsed->message,
            problemCode: $parsed->code,
            requestId: $parsed->requestId,
            reason: $parsed->reason,
            retryAfterSeconds: $parsed->retryAfterSeconds,
        );
    }

    private static function formatErrorDetail(string $body, IngestError $parsed): string
    {
        $parts = array_filter([
            $parsed->code,
            $parsed->message,
        ]);
        if ($parts !== []) {
            return implode(': ', $parts);
        }

        return substr($body, 0, 400);
    }
}
