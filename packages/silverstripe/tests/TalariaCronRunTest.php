<?php

declare(strict_types=1);

namespace Talaria\Tests;

use PHPUnit\Framework\TestCase;

final class TalariaCronRunTest extends TestCase
{
    private string $root;

    /** @var list<string> */
    private array $curlBodies = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/talaria-cron-run-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/vendor/bin', 0777, true);
        mkdir($this->root . '/bin', 0777, true);
        $runner = dirname(__DIR__) . '/bin/talaria-cron-run';
        self::assertFileIsReadable($runner);
        if (!copy($runner, $this->root . '/vendor/bin/talaria-cron-run')) {
            self::fail('could not copy talaria-cron-run');
        }
        chmod($this->root . '/vendor/bin/talaria-cron-run', 0755);

        $this->curlBodies = [];
        $log = $this->root . '/curl.log';
        file_put_contents(
            $this->root . '/bin/curl',
            '#!/bin/sh' . "\n"
            . 'log="' . str_replace('"', '\\"', $log) . '"' . "\n"
            . 'while [ "$#" -gt 0 ]; do' . "\n"
            . '  if [ "$1" = "-d" ]; then' . "\n"
            . '    shift' . "\n"
            . '    printf "%s\n" "$1" >> "$log"' . "\n"
            . '  fi' . "\n"
            . '  shift' . "\n"
            . 'done' . "\n"
            . 'exit 0' . "\n",
        );
        chmod($this->root . '/bin/curl', 0755);
        if (is_file($log)) {
            unlink($log);
        }
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function testFailureReportsExitCodeAndStderr(): void
    {
        $exit = $this->runRunner('echo boom >&2; exit 3');
        self::assertSame(3, $exit);
        $bodies = $this->readCurlBodies();
        self::assertCount(2, $bodies);
        self::assertSame('in_progress', $bodies[0]['status'] ?? '');
        self::assertSame('error', $bodies[1]['status'] ?? '');
        self::assertArrayHasKey('durationSeconds', $bodies[1]);
        $tail = (string) ($bodies[1]['logTail'] ?? '');
        self::assertStringStartsWith("exit 3\n", $tail);
        self::assertStringContainsString('boom', $tail);
    }

    public function testSuccessSendsOk(): void
    {
        $exit = $this->runRunner('exit 0');
        self::assertSame(0, $exit);
        $bodies = $this->readCurlBodies();
        self::assertSame('in_progress', $bodies[0]['status'] ?? '');
        self::assertSame('ok', $bodies[1]['status'] ?? '');
        self::assertArrayHasKey('durationSeconds', $bodies[1]);
        self::assertArrayNotHasKey('logTail', $bodies[1]);
    }

    public function testCurlFailurePreservesJobExit(): void
    {
        $curl = $this->root . '/bin/curl';
        file_put_contents(
            $curl,
            "#!/bin/sh\nwhile [ \"\$#\" -gt 0 ]; do shift; done\nexit 22\n",
        );
        chmod($curl, 0755);
        $exit = $this->runRunner('exit 4');
        self::assertSame(4, $exit);
    }

    private function runRunner(string $command): int
    {
        $token = \Talaria\Credential::exampleMonitor();
        $phpBinary = PHP_BINARY;
        if (!is_string($phpBinary) || $phpBinary === '' || !is_file($phpBinary)) {
            self::fail('PHP_BINARY is not available for runner tests');
        }
        $env = [
            'PATH' => $this->root . '/bin:' . dirname($phpBinary) . ':/usr/bin:/bin',
            'TALARIA_MONITOR_TOKEN' => $token,
            'TALARIA_URL' => 'https://ingest.example.com',
        ];
        $runner = $this->root . '/vendor/bin/talaria-cron-run';
        $descriptor = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $cmd = 'sh ' . escapeshellarg($runner) . ' ' . escapeshellarg('test-slug') . ' ' . escapeshellarg($command);
        $process = proc_open($cmd, $descriptor, $pipes, $this->root, $env);
        if (!is_resource($process)) {
            self::fail('could not start runner');
        }
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return $exit;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readCurlBodies(): array
    {
        $log = $this->root . '/curl.log';
        if (!is_file($log)) {
            return [];
        }
        $parsed = [];
        foreach (file($log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $parsed[] = $decoded;
            }
        }

        return $parsed;
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = scandir($path);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $child = $path . '/' . $item;
            if (is_dir($child)) {
                $this->removeTree($child);
            } else {
                unlink($child);
            }
        }
        rmdir($path);
    }
}