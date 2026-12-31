<?php

declare(strict_types=1);

/**
 * CGI fixture: HTTP retries must not run while the visitor is still waiting,
 * including after the page has started streaming (headers_sent() true).
 *
 * TALARIA_RETRY_MODE: mid | shutdown
 * php-cgi does not populate $argv unless register_argc_argv is on.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/PartialFailureTest.php';

use Talaria\Event;
use Talaria\SeverityLevel;
use Talaria\Tests\ResponseFakeTransport;
use Talaria\Transport\EventQueue;
use Talaria\Transport\PartialRetry;

$mode = getenv('TALARIA_RETRY_MODE') ?: 'mid';

$transport = new ResponseFakeTransport([
    ['acceptedCount' => 0, 'failedCount' => 1, 'events' => [], 'failures' => [['index' => 0, 'message' => 'Ingest queue is full']]],
    ['acceptedCount' => 1, 'failedCount' => 0, 'events' => [], 'failures' => []],
]);
$queue = new EventQueue($transport, maxBatchSize: 50, flushIntervalMs: 60_000);
$queue->enqueue(new Event(message: 'one', level: SeverityLevel::Error));

echo 'sapi=' . PHP_SAPI . "\n";
echo 'headers_sent=' . (headers_sent() ? '1' : '0') . "\n";
echo 'canWaitNow=' . (PartialRetry::canWaitNow() ? '1' : '0') . "\n";

if ($mode === 'shutdown') {
    register_shutdown_function(static function () use ($queue, $transport): void {
        $queue->flush();
        echo 'shutdown-flush calls=' . $transport->calls . "\n";
        register_shutdown_function(static function () use ($transport): void {
            echo 'after-deferred calls=' . $transport->calls . "\n";
        });
    });
    echo "queued\n";

    return;
}

echo "page-start\n";
flush();
echo 'after-output headers_sent=' . (headers_sent() ? '1' : '0') . "\n";
echo 'after-output canWaitNow=' . (PartialRetry::canWaitNow() ? '1' : '0') . "\n";

$start = microtime(true);
$queue->flush();
echo 'after-flush calls=' . $transport->calls . "\n";
echo 'after-flush elapsed=' . sprintf('%.3f', microtime(true) - $start) . "\n";

register_shutdown_function(static function () use ($transport): void {
    echo 'after-deferred calls=' . $transport->calls . "\n";
});
