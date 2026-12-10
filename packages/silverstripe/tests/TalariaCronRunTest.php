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
        $link = $this->root . '/vendor/bin/talaria-cron-run';
        if (is_link($link) || is_file($link)) {
            unlink($link);
        }
        if (!symlink($runner, $link)) {
            self::fail('could not symlink talaria-cron-run');
        }

        $this->curlBodies = [];
        $log = $this->root . '/curl.log';
        file_put_contents(
            $this->root . '/bin/curl',
            '#!/bin/sh' . "\n"
            . 'log="' . str_replace('"', '\\"', $log) . '"' . "\n"
            . 'url=""' . "\n"
            . 'auth=""' . "\n"
            . 'while [ "$#" -gt 0 ]; do' . "\n"
            . '  if [ "$1" = "-d" ]; then' . "\n"
            . '    shift' . "\n"
            . '    printf "body:%s\n" "$1" >> "$log"' . "\n"
            . '  fi' . "\n"
            . '  if [ "$1" = "-H" ]; then' . "\n"
            . '    shift' . "\n"
            . '    case "$1" in' . "\n"
            . '      Authorization:*) auth="${1#Authorization: }" ;;' . "\n"
            . '    esac' . "\n"
            . '  fi' . "\n"
            . '  case "$1" in' . "\n"
            . '    http://*|https://*) url="$1" ;;' . "\n"
            . '  esac' . "\n"
            . '  shift' . "\n"
            . 'done' . "\n"
            . 'printf "meta:%s\t%s\n" "$url" "$auth" >> "$log"' . "\n"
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

    public function testSymlinkedRunnerLoadsSnapshotViaAppPath(): void
    {
        file_put_contents(
            $this->root . '/.talaria-cron-env',
            "export TALARIA_SNAPSHOT_MARKER='from-snapshot'\n",
        );
        $exit = $this->runRunner('printf %s "$TALARIA_SNAPSHOT_MARKER"');
        self::assertSame(0, $exit);
    }

    public function testSnapshotDoesNotOverrideCrontabTokenAndUrl(): void
    {
        $crontabToken = \Talaria\Credential::exampleMonitor();
        $snapshotToken = \Talaria\Credential::exampleMonitor('nz1', str_repeat('c', 43));
        file_put_contents(
            $this->root . '/.talaria-cron-env',
            'export TALARIA_MONITOR_TOKEN=' . escapeshellarg($snapshotToken) . "\n"
            . "export TALARIA_URL='https://snapshot.example.com'\n",
        );
        $this->runRunner('exit 0', $crontabToken, 'https://crontab.example.com');
        $meta = $this->readCurlMeta();
        self::assertNotEmpty($meta);
        self::assertStringEndsWith('/v1/check-ins', $meta[0]['url']);
        self::assertStringStartsWith('https://crontab.example.com', $meta[0]['url']);
        self::assertSame('Bearer ' . $crontabToken, $meta[0]['auth']);
    }

    public function testTruncatedMultibyteStderrStillSendsErrorBody(): void
    {
        $cmd = 'printf "%1995s" "" | tr " " "a"; printf "\xe2\x80" >&2; exit 7';
        $exit = $this->runRunner($cmd);
        self::assertSame(7, $exit);
        $bodies = $this->readCurlBodies();
        self::assertCount(2, $bodies);
        self::assertSame('error', $bodies[1]['status'] ?? '');
        $tail = (string) ($bodies[1]['logTail'] ?? '');
        self::assertStringStartsWith("exit 7\n", $tail);
    }

    public function testMissingAppPathFails(): void
    {
        $runner = $this->root . '/vendor/bin/talaria-cron-run';
        $env = [
            'PATH' => $this->root . '/bin:' . dirname(PHP_BINARY) . ':/usr/bin:/bin',
            'TALARIA_MONITOR_TOKEN' => \Talaria\Credential::exampleMonitor(),
            'TALARIA_URL' => 'https://ingest.example.com',
        ];
        $descriptor = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open(
            'sh ' . escapeshellarg($runner) . ' slug true',
            $descriptor,
            $pipes,
            $this->root,
            $env,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        self::assertSame(1, $exit);
        self::assertStringContainsString('TALARIA_APP_PATH', $stderr);
    }

    private function runRunner(
        string $command,
        ?string $token = null,
        ?string $url = null,
    ): int {
        $token ??= \Talaria\Credential::exampleMonitor();
        $url ??= 'https://ingest.example.com';
        $phpBinary = PHP_BINARY;
        if (!is_string($phpBinary) || $phpBinary === '' || !is_file($phpBinary)) {
            self::fail('PHP_BINARY is not available for runner tests');
        }
        $env = [
            'PATH' => $this->root . '/bin:' . dirname($phpBinary) . ':/usr/bin:/bin',
            'TALARIA_APP_PATH' => $this->root,
            'TALARIA_MONITOR_TOKEN' => $token,
            'TALARIA_URL' => $url,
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
            if (!str_starts_with($line, 'body:')) {
                continue;
            }
            $decoded = json_decode(substr($line, 5), true);
            if (is_array($decoded)) {
                $parsed[] = $decoded;
            }
        }

        return $parsed;
    }

    /**
     * @return list<array{url: string, auth: string}>
     */
    private function readCurlMeta(): array
    {
        $log = $this->root . '/curl.log';
        if (!is_file($log)) {
            return [];
        }
        $parsed = [];
        foreach (file($log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (!str_starts_with($line, 'meta:')) {
                continue;
            }
            $rest = substr($line, 5);
            $tab = strpos($rest, "\t");
            if ($tab === false) {
                continue;
            }
            $parsed[] = [
                'url' => substr($rest, 0, $tab),
                'auth' => substr($rest, $tab + 1),
            ];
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