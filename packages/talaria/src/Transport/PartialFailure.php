<?php

declare(strict_types=1);

namespace Talaria\Transport;

use Talaria\Context\RuntimeContext;

/**
 * Per-item refusals inside an HTTP 200 ingest response.
 *
 * The server answers 200 with acceptedCount, failedCount and
 * failures: [{index, message}] when it took some items of a batch and
 * refused others. index is the item's position in the array that was sent.
 *
 * Only temporary refusals are retried: the ingest queue is full, ingest is
 * overloaded, the per-minute ingest rate limit, a stopped worker, a full
 * spill, or storage that is missing or failed. Everything else (invalid
 * payload, quota, spending cap, paused or blocked workspace, size limits,
 * unknown text) is permanent and is dropped, as before.
 */
final class PartialFailure
{
    private const TEMPORARY_PREFIXES = [
        'ingest queue is full',
        'ingest is overloaded',
        'ingest rate limit exceeded',
        'ingest worker is not running',
        'ingest spill is full',
        'ingest storage is not configured',
        'ingest storage write failed',
    ];

    /** @var \WeakMap<object, string>|null */
    private static ?\WeakMap $eventIds = null;

    public static function isTemporaryRefusal(mixed $message): bool
    {
        if (!is_string($message)) {
            return false;
        }
        $text = strtolower(trim($message));
        // Inline processing (no queue) writes the exception class name first.
        $text = (string) preg_replace(
            '/^(?:ratelimitexceeded|serviceunavailable|quotaexceeded|validationfailure|conflict|notfound|unauthorized)\s*:\s*/',
            '',
            $text,
        );
        foreach (self::TEMPORARY_PREFIXES as $prefix) {
            if (str_starts_with($text, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Indexes of items refused for a temporary reason, or null when $body is
     * not a well-formed partial refusal (then the caller keeps today's
     * behaviour: a 2xx is a success).
     *
     * Well-formed means failedCount is a positive integer, failures is a list
     * of exactly failedCount entries, and every entry has an integer index
     * inside the batch and a string message.
     *
     * @return list<int>|null
     */
    public static function temporaryRefusedIndexes(mixed $body, int $batchSize): ?array
    {
        if (!is_array($body)) {
            return null;
        }
        $failedCount = $body['failedCount'] ?? null;
        if (!is_int($failedCount) || $failedCount <= 0) {
            return null;
        }
        $failures = $body['failures'] ?? null;
        if (!is_array($failures) || !array_is_list($failures) || count($failures) !== $failedCount) {
            return null;
        }
        $retry = [];
        $seen = [];
        foreach ($failures as $failure) {
            if (!is_array($failure)) {
                return null;
            }
            $index = $failure['index'] ?? null;
            $message = $failure['message'] ?? null;
            if (!is_int($index) || $index < 0 || $index >= $batchSize || !is_string($message)) {
                return null;
            }
            if (isset($seen[$index])) {
                return null;
            }
            $seen[$index] = true;
            if (self::isTemporaryRefusal($message)) {
                $retry[] = $index;
            }
        }
        sort($retry);

        return $retry;
    }

    /**
     * Client event id for an events item, created once and kept on retries,
     * so the server can recognise a resend (32 hex chars; the server dedupes).
     */
    public static function clientEventId(object $item): string
    {
        self::$eventIds ??= new \WeakMap();
        if (!isset(self::$eventIds[$item])) {
            self::$eventIds[$item] = RuntimeContext::newId();
        }

        return self::$eventIds[$item];
    }

    /**
     * Decodes a 2xx body; null when it is empty or not a JSON object.
     *
     * @return array<string, mixed>|null
     */
    public static function decodeBody(string $body): ?array
    {
        if (trim($body) === '') {
            return null;
        }
        try {
            $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }
}
