<?php

declare(strict_types=1);

namespace Talaria\Transport;

use Talaria\Exception\TransportException;

/**
 * Bounded in-request retry of items refused for a temporary reason inside a
 * 200, for span and analytics batches. Same limits as the event queue:
 * at most EventQueue::MAX_PARTIAL_RETRIES retries, 300 ms then 600 ms plus
 * up to 20% jitter. Only refused items are resent.
 */
final class PartialRetry
{
    /** @var list<callable(): void> */
    private static array $deferred = [];

    private static bool $shutdownRegistered = false;

    private static bool $runningDeferred = false;

    /**
     * True when a retry may run here without holding a visitor: CLI, or
     * deferred work that already finished the HTTP response.
     *
     * headers_sent() is not enough. On PHP-FPM a page that has started
     * streaming still has the visitor waiting, so HTTP retries always
     * wait for shutdown unless that deferred path is already running.
     */
    public static function canWaitNow(): bool
    {
        if (self::$runningDeferred) {
            return true;
        }

        return \PHP_SAPI === 'cli' || \PHP_SAPI === 'phpdbg';
    }

    /**
     * Runs the bounded retry now when that cannot delay the visitor's
     * response; otherwise keeps it for the end of the request, after the
     * response is finished (fastcgi_finish_request when available).
     *
     * @param callable(): void $retry
     */
    public static function runOrDefer(callable $retry): void
    {
        if (self::canWaitNow()) {
            $retry();

            return;
        }
        self::$deferred[] = $retry;
        self::registerShutdown();
    }

    /**
     * Sleeps before a retry only when the wait cannot hold a visitor's
     * response open: CLI, or deferred work after fastcgi_finish_request.
     * Elsewhere (built-in server, mod_php) the connection stays open until
     * shutdown ends, so retries go at once.
     */
    public static function sleepBeforeRetry(int $waitMs): void
    {
        if (\PHP_SAPI === 'cli' || \PHP_SAPI === 'phpdbg') {
            usleep($waitMs * 1000);

            return;
        }
        if (self::$runningDeferred && \function_exists('fastcgi_finish_request')) {
            usleep($waitMs * 1000);
        }
    }

    /** Sends deferred retries, after finishing the response when possible. */
    public static function runDeferred(): void
    {
        // Allow a later shutdown flush to register again. A shutdown
        // function registered during shutdown still runs.
        self::$shutdownRegistered = false;
        if (self::$deferred === []) {
            return;
        }
        $pending = self::$deferred;
        self::$deferred = [];
        if (\function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        self::$runningDeferred = true;
        try {
            foreach ($pending as $retry) {
                try {
                    $retry();
                } catch (\Throwable) {
                    // never break shutdown
                }
            }
        } finally {
            self::$runningDeferred = false;
        }
    }

    private static function registerShutdown(): void
    {
        if (self::$shutdownRegistered) {
            return;
        }
        self::$shutdownRegistered = true;
        register_shutdown_function(self::runDeferred(...));
    }

    /**
     * @template T of object
     * @param list<T> $items
     * @param array<string, mixed>|null $body
     * @param callable(list<T>): (array<string, mixed>|null) $send
     * @param (callable(TransportException): void)|null $onError
     */
    public static function retryRefused(array $items, ?array $body, callable $send, $onError): void
    {
        for ($attempt = 1; $attempt <= EventQueue::MAX_PARTIAL_RETRIES; $attempt++) {
            $indexes = PartialFailure::temporaryRefusedIndexes($body, count($items));
            if ($indexes === null || $indexes === []) {
                return;
            }
            $items = array_map(static fn(int $i) => $items[$i], $indexes);
            $baseMs = 300 * (2 ** ($attempt - 1));
            $waitMs = $baseMs + (int) (mt_rand() / mt_getrandmax() * 0.2 * $baseMs);
            self::sleepBeforeRetry($waitMs);
            try {
                $body = $send($items);
            } catch (TransportException $e) {
                if ($onError !== null) {
                    $onError($e);
                }

                return;
            } catch (\Throwable $e) {
                if ($onError !== null) {
                    $onError(new TransportException('Talaria batch send failed: ' . $e->getMessage(), null, $e));
                }

                return;
            }
        }
    }
}
