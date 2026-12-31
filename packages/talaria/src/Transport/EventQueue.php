<?php

declare(strict_types=1);

namespace Talaria\Transport;

use Talaria\Event;
use Talaria\Exception\TransportException;

/**
 * In-memory queue that drains via /v1/events on size or age thresholds.
 *
 * @phpstan-type ClockCallable callable(): float
 * @phpstan-type ErrorHandlerCallable callable(TransportException): void
 */
final class EventQueue
{
    /**
     * PHP is per request, so a refused item is retried inside the same flush,
     * at most this many times, with a short backoff. Worst case adds about
     * 0.9 s of waiting per flush (0.3 s + 0.6 s, each plus up to 20% jitter).
     */
    public const MAX_PARTIAL_RETRIES = 2;

    private const PARTIAL_RETRY_BASE_MS = 300;

    /** @var list<array{event: Event, enqueuedAt: float}> */
    private array $buffer = [];

    private bool $draining = false;

    /**
     * @param ClockCallable|null $clock Returns unix time in seconds (fractional ok)
     * @param ErrorHandlerCallable|null $onError
     */
    public function __construct(
        private readonly TransportInterface $transport,
        private readonly int $maxBatchSize = 50,
        private readonly int $flushIntervalMs = 2000,
        private $clock = null,
        private $onError = null,
        /** @var (callable(): bool)|null */
        private $isPaused = null,
    ) {
        $this->clock ??= static fn (): float => microtime(true);
    }

    public function enqueue(Event $event): void
    {
        // One id per enqueue, not per object: the same Event object enqueued
        // twice is two events. The clone keeps its id across retries.
        // A clone is a new object, so it gets its own id; WeakMap entries are
        // not copied by clone.
        $event = clone $event;
        $this->buffer[] = [
            'event' => $event,
            'enqueuedAt' => ($this->clock)(),
        ];

        if ($this->shouldFlush()) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->draining || $this->buffer === [] || $this->isPaused()) {
            return;
        }

        $this->draining = true;
        try {
            while ($this->buffer !== []) {
                $slice = array_splice($this->buffer, 0, $this->maxBatchSize);
                /** @var list<Event> $events */
                $events = array_map(static fn (array $item) => $item['event'], $slice);

                try {
                    if ($this->transport instanceof ResponseTransportInterface) {
                        $body = $this->transport->sendBatchForResponse($events);
                    } else {
                        $this->transport->sendBatch($events);
                        $body = null;
                    }
                    PartialRetry::runOrDefer(function () use ($events, $body): void {
                        $this->retryRefused($events, $body);
                    });
                } catch (TransportException $e) {
                    if ($this->onError !== null) {
                        ($this->onError)($e);
                    }
                } catch (\Throwable $e) {
                    // Encoding, client or other faults never reach the host app.
                    if ($this->onError !== null) {
                        ($this->onError)(new TransportException('Talaria batch send failed: ' . $e->getMessage(), null, $e));
                    }
                    // Drop failed batch — no poison-pill retry loop in v1
                }
            }
        } finally {
            $this->draining = false;
        }
    }

    /**
     * Resends only the items refused for a temporary reason inside a 200.
     * Accepted items are never resent; permanent refusals are dropped.
     * Any error on a retry drops the remaining refused items (no loop).
     *
     * @param list<Event> $events
     * @param array<string, mixed>|null $body
     */
    private function retryRefused(array $events, ?array $body): void
    {
        for ($attempt = 1; $attempt <= self::MAX_PARTIAL_RETRIES; $attempt++) {
            $indexes = PartialFailure::temporaryRefusedIndexes($body, count($events));
            if ($indexes === null || $indexes === []) {
                return;
            }
            $events = array_map(static fn(int $i) => $events[$i], $indexes);
            $baseMs = self::PARTIAL_RETRY_BASE_MS * (2 ** ($attempt - 1));
            $waitMs = $baseMs + (int) (mt_rand() / mt_getrandmax() * 0.2 * $baseMs);
            PartialRetry::sleepBeforeRetry($waitMs);
            try {
                if (!$this->transport instanceof ResponseTransportInterface) {
                    return;
                }
                $body = $this->transport->sendBatchForResponse($events);
            } catch (TransportException $e) {
                if ($this->onError !== null) {
                    ($this->onError)($e);
                }

                return;
            } catch (\Throwable $e) {
                if ($this->onError !== null) {
                    ($this->onError)(new TransportException('Talaria batch send failed: ' . $e->getMessage(), null, $e));
                }

                return;
            }
        }
    }

    public function count(): int
    {
        return count($this->buffer);
    }

    private function isPaused(): bool
    {
        return $this->isPaused !== null && ($this->isPaused)();
    }

    private function shouldFlush(): bool
    {
        if (count($this->buffer) >= $this->maxBatchSize) {
            return true;
        }

        if ($this->flushIntervalMs <= 0 || $this->buffer === []) {
            return false;
        }

        $oldest = $this->buffer[0]['enqueuedAt'];
        $ageMs = (($this->clock)() - $oldest) * 1000.0;

        return $ageMs >= $this->flushIntervalMs;
    }
}
