<?php

declare(strict_types=1);

namespace Talaria\Tests;

use PHPUnit\Framework\TestCase;
use Talaria\Event;
use Talaria\Exception\TransportException;
use Talaria\SeverityLevel;
use Talaria\Transport\EventQueue;
use Talaria\Transport\PartialFailure;
use Talaria\Transport\ResponseTransportInterface;
use Talaria\Transport\TransportInterface;

final class ResponseFakeTransport implements TransportInterface, ResponseTransportInterface
{
    /** @var list<list<string>> */
    public array $sent = [];

    /** @var list<list<string>> */
    public array $sentIds = [];

    public int $calls = 0;

    /** @param list<mixed> $responses Bodies or exceptions, last repeats */
    public function __construct(private array $responses) {}

    public function sendBatch(array $events): void
    {
        $this->sendBatchForResponse($events);
    }

    public function sendBatchForResponse(array $events): ?array
    {
        $this->sent[] = array_map(static fn(Event $e) => $e->message, $events);
        $this->sentIds[] = array_map(static fn(Event $e) => (string) $e->toWire()['eventId'], $events);
        $r = $this->responses[min($this->calls, count($this->responses) - 1)];
        $this->calls++;
        if ($r instanceof \Throwable) {
            throw $r;
        }

        return is_array($r) ? $r : null;
    }
}

final class PartialFailureTest extends TestCase
{
    private const FULL = 'Ingest queue is full';

    private function event(string $m): Event
    {
        return new Event(message: $m, level: SeverityLevel::Error);
    }

    /** @param list<array{index: int, message: string}> $failures */
    private function partial(array $failures, int $size): array
    {
        return ['acceptedCount' => $size - count($failures), 'failedCount' => count($failures), 'events' => [], 'failures' => $failures];
    }

    /** @return list<Event> */
    private function events(int $n): array
    {
        return array_map(fn(int $i) => $this->event('e' . $i), range(0, $n - 1));
    }

    private function queue(ResponseFakeTransport $t, ?callable $onError = null): EventQueue
    {
        $q = new EventQueue($t, maxBatchSize: 50, flushIntervalMs: 60_000, onError: $onError);
        foreach ($this->events(20) as $e) {
            $q->enqueue($e);
        }

        return $q;
    }

    public function testClassifiesReasons(): void
    {
        foreach ([self::FULL, 'Ingest is overloaded', 'Ingest rate limit exceeded (100/min)', 'RateLimitExceeded: Ingest queue is full', 'ServiceUnavailable: Ingest storage write failed', 'Ingest spill is full'] as $m) {
            self::assertTrue(PartialFailure::isTemporaryRefusal($m), $m);
        }
        foreach (['message is required', 'Data transfer quota exceeded for free plan', 'New ingest is paused at the stored-bytes limit; nothing is deleted', 'QuotaExceeded: x', 'eventId must be a UUID or 32 hex characters', 'unknown', ''] as $m) {
            self::assertFalse(PartialFailure::isTemporaryRefusal($m), $m);
        }
    }

    public function testMalformedDetailsMeanNoRetry(): void
    {
        self::assertNull(PartialFailure::temporaryRefusedIndexes(null, 3));
        self::assertNull(PartialFailure::temporaryRefusedIndexes(['failedCount' => 1], 3));
        self::assertNull(PartialFailure::temporaryRefusedIndexes(['failedCount' => 2, 'failures' => [['index' => 1, 'message' => self::FULL]]], 3));
        self::assertNull(PartialFailure::temporaryRefusedIndexes(['failedCount' => 1, 'failures' => [['index' => 9, 'message' => self::FULL]]], 3));
        self::assertNull(PartialFailure::temporaryRefusedIndexes(['failedCount' => 1, 'failures' => [['index' => '1', 'message' => self::FULL]]], 3));
        self::assertNull(PartialFailure::temporaryRefusedIndexes(['failedCount' => 1, 'failures' => [['index' => 1]]], 3));
        self::assertSame([2], PartialFailure::temporaryRefusedIndexes($this->partial([['index' => 2, 'message' => self::FULL]], 3), 3));
    }

    public function testRetriesOnlyRefusedItemsWithSameEventIds(): void
    {
        $failures = [];
        for ($i = 6; $i < 20; $i++) {
            $failures[] = ['index' => $i, 'message' => self::FULL];
        }
        $t = new ResponseFakeTransport([$this->partial($failures, 20), $this->partial([], 0)]);
        $q = $this->queue($t);
        $q->flush();
        self::assertSame(2, $t->calls);
        self::assertCount(20, $t->sent[0]);
        self::assertSame(array_map(fn($i) => 'e' . $i, range(6, 19)), $t->sent[1]);
        self::assertSame(array_slice($t->sentIds[0], 6), $t->sentIds[1]);
        self::assertCount(20, array_unique($t->sentIds[0]));
    }

    public function testMixedTemporaryAndPermanentRetriesOnlyTemporary(): void
    {
        $t = new ResponseFakeTransport([$this->partial([
            ['index' => 1, 'message' => 'message is required'],
            ['index' => 2, 'message' => self::FULL],
            ['index' => 3, 'message' => 'Data transfer quota exceeded for free plan'],
            ['index' => 4, 'message' => 'RateLimitExceeded: Ingest queue is full'],
        ], 20), null]);
        $q = $this->queue($t);
        $q->flush();
        self::assertSame(['e2', 'e4'], $t->sent[1]);
    }

    public function testRepeatedRefusalStopsAtLimit(): void
    {
        $t = new ResponseFakeTransport([$this->partial([['index' => 0, 'message' => self::FULL]], 20)]);
        $q = $this->queue($t);
        $start = microtime(true);
        $q->flush();
        self::assertSame(1 + EventQueue::MAX_PARTIAL_RETRIES, $t->calls);
        self::assertLessThan(2.0, microtime(true) - $start);
    }

    public function testMalformedResponseIsSuccess(): void
    {
        $t = new ResponseFakeTransport([['failedCount' => 3, 'failures' => 'nope']]);
        $q = $this->queue($t);
        $q->flush();
        self::assertSame(1, $t->calls);
    }

    public function testRetryErrorIsReportedNotThrown(): void
    {
        $errors = [];
        $t = new ResponseFakeTransport([$this->partial([['index' => 0, 'message' => self::FULL]], 20), new TransportException('boom', 503)]);
        $q = $this->queue($t, function (TransportException $e) use (&$errors): void {
            $errors[] = $e->getMessage();
        });
        $q->flush();
        self::assertSame(2, $t->calls);
        self::assertSame(['boom'], $errors);
    }

    public function testTransportWithoutResponseKeepsOldBehaviour(): void
    {
        $t = new FakeTransport();
        $q = new EventQueue($t, maxBatchSize: 50, flushIntervalMs: 60_000);
        foreach ($this->events(3) as $e) {
            $q->enqueue($e);
        }
        $q->flush();
        self::assertSame(1, $t->batchCount());
    }

    public function testSameEventObjectEnqueuedTwiceGetsTwoEventIds(): void
    {
        $t = new ResponseFakeTransport([$this->partial([], 0)]);
        $q = new EventQueue($t, maxBatchSize: 50, flushIntervalMs: 60_000);
        $same = new Event(message: 'same', level: SeverityLevel::Error);
        $q->enqueue($same);
        $q->enqueue($same);
        $q->flush();
        self::assertCount(2, $t->sentIds[0]);
        self::assertNotSame($t->sentIds[0][0], $t->sentIds[0][1]);
    }

    public function testRetryKeepsTheIdAssignedAtEnqueue(): void
    {
        $t = new ResponseFakeTransport([
            $this->partial([['index' => 0, 'message' => self::FULL]], 1),
            $this->partial([], 0),
        ]);
        $q = new EventQueue($t, maxBatchSize: 50, flushIntervalMs: 60_000);
        $q->enqueue(new Event(message: 'one', level: SeverityLevel::Error));
        $q->flush();
        self::assertSame(2, $t->calls);
        self::assertSame($t->sentIds[0][0], $t->sentIds[1][0]);
    }

    public function testHttpFlushAfterOutputDefersRetryUntilShutdown(): void
    {
        $output = $this->runCgiFixture('mid');
        self::assertStringContainsString('after-output headers_sent=1', $output);
        self::assertStringContainsString('after-output canWaitNow=0', $output);
        self::assertStringContainsString('after-flush calls=1', $output);
        self::assertMatchesRegularExpression('/after-flush elapsed=0\.\d+/', $output);
        self::assertStringContainsString('after-deferred calls=2', $output);
        self::assertDoesNotMatchRegularExpression('/after-flush elapsed=[1-9]/', $output);
    }

    public function testHttpShutdownFlushStillSendsRetries(): void
    {
        $output = $this->runCgiFixture('shutdown');
        self::assertStringContainsString('queued', $output);
        self::assertStringContainsString('after-deferred calls=2', $output);
    }

    private function runCgiFixture(string $mode): string
    {
        $cgi = $this->phpCgiBinary();
        if ($cgi === null) {
            self::markTestSkipped('php-cgi is required to exercise non-CLI retry deferral');
        }

        $script = __DIR__ . '/fixtures/partial-retry-http.php';
        $command = [
            $cgi,
            '-d', 'output_buffering=0',
            '-d', 'implicit_flush=1',
            '-q',
            $script,
        ];
        $spec = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $env = getenv();
        if (!is_array($env)) {
            $env = [];
        }
        $env['TALARIA_RETRY_MODE'] = $mode;
        $process = proc_open($command, $spec, $pipes, null, $env);
        self::assertNotFalse($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        self::assertSame(0, $status, (string) $stderr . (string) $stdout);

        return (string) $stdout;
    }

    private function phpCgiBinary(): ?string
    {
        $candidates = [
            dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi',
            'php-cgi',
        ];
        foreach ($candidates as $candidate) {
            if ($candidate !== 'php-cgi' && is_executable($candidate)) {
                return $candidate;
            }
        }

        $which = trim((string) shell_exec('command -v php-cgi 2>/dev/null'));

        return $which !== '' && is_executable($which) ? $which : null;
    }
}
