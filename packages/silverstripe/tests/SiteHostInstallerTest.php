<?php

declare(strict_types=1);

namespace Talaria\Tests;

use PHPUnit\Framework\TestCase;
use Talaria\SilverStripe\SiteHost\CheckInTransport;
use Talaria\SilverStripe\SiteHost\SiteHostInstaller;
use Talaria\SilverStripe\SiteHost\SiteHostInstallException;

final class SiteHostInstallerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/talaria-sitehost-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/app/talaria/sitehost', 0777, true);
        mkdir($this->root . '/cron', 0777, true);
        mkdir($this->root . '/supervisor', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function testInvalidJsonFails(): void
    {
        $this->expectException(SiteHostInstallException::class);
        $this->expectExceptionMessage('not valid JSON');
        SiteHostInstaller::parseSpec('{');
    }

    public function testMissingCommandFails(): void
    {
        $this->expectException(SiteHostInstallException::class);
        $this->expectExceptionMessage('needs command');
        SiteHostInstaller::parseSpec(json_encode([
            'jobs' => [[
                'slug' => 'process-job-queue',
                'crontab' => '* * * * *',
            ]],
        ], JSON_THROW_ON_ERROR));
    }

    public function testReconcileCommentsLegacyAndIsIdempotent(): void
    {
        $jobs = $this->jobs();
        $legacy = <<<'CRON'
MAILTO=""
* * * * * cd /container/application && vendor/bin/sake dev/tasks/ProcessJobQueueTask
0 1 * * * cd /container/application && vendor/bin/sake dev/tasks/SyncCareersDataTask w=1 >> /container/logs/cron-sync-careers.log 2>&1
0 0 * * * cd /container/application && vendor/bin/sake dev/tasks/SomethingElse
CRON;
        $tokens = [
            'process-job-queue' => \Talaria\Credential::exampleMonitor(),
            'sync-careers' => \Talaria\Credential::exampleMonitor('nz1', str_repeat('b', 43)),
        ];
        $app = '/container/application';
        $once = SiteHostInstaller::reconcileCrontab($legacy, $jobs, 'https://ingest.newtalaria.com', $tokens, $app);
        $twice = SiteHostInstaller::reconcileCrontab($once, $jobs, 'https://ingest.newtalaria.com/', $tokens, $app);

        self::assertSame($once, $twice);
        self::assertSame(1, substr_count($twice, SiteHostInstaller::CRON_BEGIN));
        self::assertSame(1, substr_count($twice, SiteHostInstaller::CRON_END));
        self::assertSame(1, substr_count($twice, '# talaria-monitor:process-job-queue'));
        self::assertStringContainsString('# talaria-sitehost retired * * * * * cd /container/application && vendor/bin/sake dev/tasks/ProcessJobQueueTask', $twice);
        self::assertStringContainsString('SomethingElse', $twice);
        self::assertDoesNotMatchRegularExpression('/^0 1 \* \* \* cd /m', $twice);
        self::assertStringContainsString('talaria-cron-run', $twice);
        self::assertStringNotContainsString('curl -fsS', $twice);
        self::assertStringContainsString('TALARIA_URL=', $twice);
        self::assertStringContainsString('TALARIA_APP_PATH=' . escapeshellarg($app), $twice);
    }

    public function testExistingMonitorLinesFoldIntoOneBlock(): void
    {
        $jobs = [$this->jobs()[0]];
        $existing = "* * * * * curl https://api.example/v1/check-ins; cd /container/application && vendor/bin/sake dev/tasks/ProcessJobQueueTask; exit 0 # talaria-monitor:process-job-queue\n";
        $once = SiteHostInstaller::reconcileCrontab($existing, $jobs, 'https://ingest.newtalaria.com', [
            'process-job-queue' => \Talaria\Credential::exampleMonitor(),
        ], '/container/application');

        self::assertSame(1, substr_count($once, 'ProcessJobQueueTask'));
        self::assertStringContainsString(SiteHostInstaller::CRON_BEGIN, $once);
    }

    public function testSupervisorBlockIsReplacedInPlace(): void
    {
        $existing = "[program:cron]\ncommand=cron -f\n\n"
            . SiteHostInstaller::PROBE_BEGIN . "\ncommand=old\n" . SiteHostInstaller::PROBE_END . "\n"
            . SiteHostInstaller::PROBE_BEGIN . "\ncommand=older\n" . SiteHostInstaller::PROBE_END . "\n";
        $once = SiteHostInstaller::reconcileSupervisor($existing, '/container/application');
        $twice = SiteHostInstaller::reconcileSupervisor($once, '/container/application/');

        self::assertSame($once, $twice);
        self::assertSame(1, substr_count($twice, '[program:talaria-sitehost-probe]'));
        self::assertStringContainsString('command=/container/application/vendor/bin/talaria-sitehost-probe', $twice);
        self::assertStringContainsString('[program:cron]', $twice);
        self::assertStringNotContainsString('command=old', $twice);
    }

    public function testBrokenProbeBlockFails(): void
    {
        $this->expectException(SiteHostInstallException::class);
        $this->expectExceptionMessage('end-talaria-sitehost-probe');
        SiteHostInstaller::reconcileSupervisor(SiteHostInstaller::PROBE_BEGIN . "\ncommand=old\n", '/container/application');
    }

    public function testFailedRegistrationDoesNotWriteCrontab(): void
    {
        $this->writeSpec();
        $cron = $this->root . '/cron/crontab';
        file_put_contents($cron, "MAILTO=\"\"\n* * * * * cd /container/application && vendor/bin/sake dev/tasks/ProcessJobQueueTask\n");
        $supervisor = $this->root . '/supervisor/supervisord.conf';
        file_put_contents($supervisor, "[program:cron]\ncommand=cron -f\n");
        $transport = self::transport(static fn (): array => [
            'code' => 400,
            'body' => json_encode(['data' => ['message' => 'API key lacks required scope: monitors:write']], JSON_THROW_ON_ERROR),
            'headers' => [],
        ]);

        try {
            $this->installer($transport)->install();
            self::fail('expected the registration to fail');
        } catch (SiteHostInstallException $exception) {
            self::assertStringContainsString('HTTP 400', $exception->getMessage());
            self::assertStringContainsString('monitors:write', $exception->getMessage());
        }

        $written = (string) file_get_contents($cron);
        self::assertStringNotContainsString('talaria-sitehost begin', $written);
        self::assertStringNotContainsString('[program:talaria-sitehost-probe]', (string) file_get_contents($supervisor));
    }

    public function testSecondRunReusesMonitorToken(): void
    {
        $this->writeSpec();
        $supervisor = $this->root . '/supervisor/supervisord.conf';
        file_put_contents($supervisor, "[program:cron]\ncommand=cron -f\n");
        $calls = 0;
        $transport = self::transport(static function () use (&$calls): array {
            $calls++;
            $token = $calls === 1 ? \Talaria\Credential::exampleMonitor() : \Talaria\Credential::exampleMonitor('nz1', str_repeat('b', 43));

            return [
                'code' => 200,
                'body' => json_encode(['monitorToken' => $token], JSON_THROW_ON_ERROR),
                'headers' => [],
            ];
        });
        $installer = $this->installer($transport);
        $installer->install();
        $installer->install();

        self::assertSame(2, $calls);
        $cron = (string) file_get_contents($this->root . '/cron/crontab');
        self::assertSame(1, substr_count($cron, SiteHostInstaller::CRON_BEGIN));
        self::assertStringContainsString(\Talaria\Credential::exampleMonitor(), $cron);
        self::assertStringContainsString(\Talaria\Credential::exampleMonitor('nz1', str_repeat('b', 43)), $cron);
        self::assertSame(1, substr_count((string) file_get_contents($supervisor), '[program:talaria-sitehost-probe]'));
        $tokens = (string) file_get_contents($this->root . '/app/.talaria-monitor-tokens');
        self::assertStringContainsString('process-job-queue=' . \Talaria\Credential::exampleMonitor(), $tokens);
        self::assertStringContainsString('sync-careers=' . \Talaria\Credential::exampleMonitor('nz1', str_repeat('b', 43)), $tokens);
    }

    public function testPartialRegistrationCanBeRerun(): void
    {
        $this->writeSpec();
        file_put_contents($this->root . '/supervisor/supervisord.conf', "[program:cron]\ncommand=cron -f\n");
        $attempts = 0;
        $transport = self::transport(static function () use (&$attempts): array {
            $attempts++;
            if ($attempts === 1) {
                return ['code' => 200, 'body' => json_encode(['monitorToken' => \Talaria\Credential::exampleMonitor()], JSON_THROW_ON_ERROR), 'headers' => []];
            }
            if ($attempts === 2) {
                return ['code' => 400, 'body' => json_encode(['message' => 'unavailable'], JSON_THROW_ON_ERROR), 'headers' => []];
            }

            return ['code' => 200, 'body' => json_encode(['monitorToken' => \Talaria\Credential::exampleMonitor('nz1', str_repeat('b', 43))], JSON_THROW_ON_ERROR), 'headers' => []];
        });
        $installer = $this->installer($transport);
        try {
            $installer->install();
            self::fail('expected the second check-in to fail');
        } catch (SiteHostInstallException $exception) {
            self::assertStringContainsString('sync-careers', $exception->getMessage());
        }
        self::assertFileDoesNotExist($this->root . '/cron/crontab');
        self::assertStringContainsString('process-job-queue=' . \Talaria\Credential::exampleMonitor(), (string) file_get_contents($this->root . '/app/.talaria-monitor-tokens'));

        $installer->install();
        $cron = (string) file_get_contents($this->root . '/cron/crontab');
        self::assertStringContainsString(\Talaria\Credential::exampleMonitor(), $cron);
        self::assertStringContainsString(\Talaria\Credential::exampleMonitor('nz1', str_repeat('b', 43)), $cron);
        self::assertSame(3, $attempts);
    }

    public function testDropsBadTokenLinesRotateInBodyAndNoTokenLeak(): void
    {
        $this->writeSpec();
        file_put_contents($this->root . '/supervisor/supervisord.conf', "[program:cron]\ncommand=cron -f\n");
        $goodA = \Talaria\Credential::exampleMonitor();
        $goodB = \Talaria\Credential::exampleMonitor('nz1', str_repeat('b', 43));
        $newA = \Talaria\Credential::exampleMonitor('nz1', str_repeat('d', 43));
        $tokenFile = $this->root . '/app/.talaria-monitor-tokens';
        file_put_contents($tokenFile, implode("\n", [
            'not-a-line',
            'bad slug name=' . $goodA,
            'process-job-queue=not_a_valid_monitor_token',
            'process-job-queue=' . $goodA,
            'process-job-queue=' . \Talaria\Credential::exampleMonitor('nz1', str_repeat('c', 43)),
            'old-removed-job=' . $goodB,
            'sync-careers=' . $goodB,
        ]) . "\n");
        $bodies = [];
        $calls = 0;
        $transport = new class ($bodies, $calls, $newA, $goodB) implements CheckInTransport {
            /** @param list<string> $bodies */
            public function __construct(
                private array &$bodies,
                private int &$calls,
                private string $newA,
                private string $goodB,
            ) {
            }

            public function post(string $url, string $apiKey, string $json): array
            {
                $this->bodies[] = $json;
                $this->calls++;
                if ($this->calls === 1) {
                    return ['code' => 200, 'body' => json_encode(['monitorToken' => $this->newA], JSON_THROW_ON_ERROR), 'headers' => []];
                }

                return ['code' => 200, 'body' => json_encode(['monitorToken' => $this->goodB], JSON_THROW_ON_ERROR), 'headers' => []];
            }
        };
        $lines = [];
        $installer = $this->installer($transport, null, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $installer->install();
        $output = implode("\n", $lines);
        self::assertStringContainsString('line 1', $output);
        self::assertStringContainsString('line 3 (slug process-job-queue)', $output);
        self::assertStringContainsString('duplicate slug', $output);
        self::assertStringContainsString('re-registering', $output);
        self::assertStringContainsString('line 6 (slug old-removed-job)', $output);
        self::assertStringContainsString('slug no longer in monitors.json; removed', $output);
        self::assertStringNotContainsString('old-removed-job): stale slug', $output);
        self::assertStringNotContainsString($goodA, $output);
        self::assertStringNotContainsString($goodB, $output);
        self::assertSame(1, $calls);
        $decoded = json_decode($bodies[0], true, 32, JSON_THROW_ON_ERROR);
        self::assertTrue($decoded['rotateMonitorToken'] ?? false);
        $tokens = (string) file_get_contents($tokenFile);
        self::assertStringContainsString('process-job-queue=' . $newA, $tokens);
        self::assertStringContainsString('sync-careers=' . $goodB, $tokens);
        $cron = (string) file_get_contents($this->root . '/cron/crontab');
        self::assertStringContainsString($newA, $cron);
    }

    public function testRegistrationRetries429WithRetryAfterHeader(): void
    {
        $this->writeSingleJobSpec();
        file_put_contents($this->root . '/supervisor/supervisord.conf', "[program:cron]\ncommand=cron -f\n");
        $slept = [];
        $calls = 0;
        $transport = self::transport(static function () use (&$calls): array {
            $calls++;
            if ($calls <= 2) {
                return [
                    'code' => 429,
                    'body' => json_encode(['message' => 'rate limited'], JSON_THROW_ON_ERROR),
                    'headers' => ['retry-after' => '7'],
                ];
            }

            return [
                'code' => 200,
                'body' => json_encode(['monitorToken' => \Talaria\Credential::exampleMonitor()], JSON_THROW_ON_ERROR),
                'headers' => [],
            ];
        });
        $lines = [];
        $installer = $this->installer($transport, static function (int $seconds) use (&$slept): void {
            $slept[] = $seconds;
        }, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $installer->install();
        self::assertSame([8, 8], $slept);
        self::assertStringContainsString('retrying in 8s (attempt 1 of 2)', implode("\n", $lines));
        self::assertStringContainsString(SiteHostInstaller::CRON_BEGIN, (string) file_get_contents($this->root . '/cron/crontab'));
    }

    public function testRegistration429WithoutRetryAfterSleeps61(): void
    {
        $this->writeSingleJobSpec();
        file_put_contents($this->root . '/supervisor/supervisord.conf', "[program:cron]\ncommand=cron -f\n");
        $slept = [];
        $calls = 0;
        $transport = self::transport(static function () use (&$calls): array {
            $calls++;
            if ($calls === 1) {
                return ['code' => 429, 'body' => '{}', 'headers' => []];
            }

            return [
                'code' => 200,
                'body' => json_encode(['monitorToken' => \Talaria\Credential::exampleMonitor()], JSON_THROW_ON_ERROR),
                'headers' => [],
            ];
        });
        $installer = $this->installer($transport, static function (int $seconds) use (&$slept): void {
            $slept[] = $seconds;
        });
        $installer->install();
        self::assertSame([61], $slept);
    }

    public function testRegistrationTriple429FailsWithoutCrontab(): void
    {
        $this->writeSingleJobSpec();
        $cron = $this->root . '/cron/crontab';
        file_put_contents($cron, "MAILTO=\"\"\n");
        file_put_contents($this->root . '/supervisor/supervisord.conf', "[program:cron]\ncommand=cron -f\n");
        $slept = [];
        $calls = 0;
        $transport = self::transport(static function () use (&$calls): array {
            $calls++;

            return ['code' => 429, 'body' => '{"message":"slow down"}', 'headers' => []];
        });
        $installer = $this->installer($transport, static function (int $seconds) use (&$slept): void {
            $slept[] = $seconds;
        });
        try {
            $installer->install();
            self::fail('expected rate limit exhaustion');
        } catch (SiteHostInstallException $exception) {
            self::assertStringContainsString('HTTP 429', $exception->getMessage());
        }
        self::assertSame(2, count($slept));
        self::assertSame(3, $calls);
        self::assertStringNotContainsString('talaria-sitehost begin', (string) file_get_contents($cron));
    }

    public function testCommandWithPercentFails(): void
    {
        $this->expectException(SiteHostInstallException::class);
        $this->expectExceptionMessage('cannot contain %');
        SiteHostInstaller::parseSpec(json_encode([
            'jobs' => [[
                'slug' => 'nightly',
                'crontab' => '0 0 * * *',
                'command' => 'echo %date%',
            ]],
        ], JSON_THROW_ON_ERROR));
    }

    public function testCronEnvSnapshotExcludesSecretsAndRoundTrips(): void
    {
        $app = $this->root . '/app';
        $previousKey = getenv('TALARIA_API_KEY');
        $previousDb = getenv('SS_DATABASE_SERVER');
        $previousQuote = getenv('TALARIA_SNAPSHOT_QUOTE');
        $previousPwd = getenv('PWD');
        $previousMonitor = getenv('TALARIA_MONITOR_TOKEN');
        putenv('TALARIA_API_KEY=tal_sk_prod_nz1_should-not-appear');
        putenv('TALARIA_MONITOR_TOKEN=' . \Talaria\Credential::exampleMonitor());
        putenv('SS_DATABASE_SERVER=db.internal.example');
        putenv('TALARIA_SNAPSHOT_QUOTE=it\'s $HOME');
        putenv('PWD=/should-not-export');
        try {
            SiteHostInstaller::writeCronEnvSnapshot($app);
        } finally {
            if ($previousMonitor === false) {
                putenv('TALARIA_MONITOR_TOKEN');
            } else {
                putenv('TALARIA_MONITOR_TOKEN=' . $previousMonitor);
            }
            if ($previousKey === false) {
                putenv('TALARIA_API_KEY');
            } else {
                putenv('TALARIA_API_KEY=' . $previousKey);
            }
            if ($previousDb === false) {
                putenv('SS_DATABASE_SERVER');
            } else {
                putenv('SS_DATABASE_SERVER=' . $previousDb);
            }
            if ($previousQuote === false) {
                putenv('TALARIA_SNAPSHOT_QUOTE');
            } else {
                putenv('TALARIA_SNAPSHOT_QUOTE=' . $previousQuote);
            }
            if ($previousPwd === false) {
                putenv('PWD');
            } else {
                putenv('PWD=' . $previousPwd);
            }
        }

        $path = $app . '/.talaria-cron-env';
        self::assertFileExists($path);
        self::assertSame(0600, fileperms($path) & 0777);
        $content = (string) file_get_contents($path);
        self::assertStringNotContainsString('TALARIA_API_KEY', $content);
        self::assertStringNotContainsString('TALARIA_MONITOR_TOKEN', $content);
        self::assertStringNotContainsString('should-not-appear', $content);
        self::assertStringNotContainsString('export PWD=', $content);
        $roundTrip = shell_exec(
            'sh -c ' . escapeshellarg('. ' . $path . '; printf %s "$SS_DATABASE_SERVER"'),
        );
        self::assertSame('db.internal.example', $roundTrip);
        $quoted = shell_exec(
            'sh -c ' . escapeshellarg('. ' . $path . '; printf %s "$TALARIA_SNAPSHOT_QUOTE"'),
        );
        self::assertSame("it's \$HOME", $quoted);
    }

    public function testInstallWritesCronEnvSnapshot(): void
    {
        $this->writeSingleJobSpec();
        file_put_contents($this->root . '/supervisor/supervisord.conf', "[program:cron]\ncommand=cron -f\n");
        putenv('SS_DATABASE_SERVER=install-snapshot-db');
        $transport = self::transport(static fn (): array => [
            'code' => 200,
            'body' => json_encode(['monitorToken' => \Talaria\Credential::exampleMonitor()], JSON_THROW_ON_ERROR),
            'headers' => [],
        ]);
        $this->installer($transport)->install();
        self::assertFileExists($this->root . '/app/.talaria-cron-env');
        self::assertSame(0600, fileperms($this->root . '/app/.talaria-cron-env') & 0777);
    }

    public function testRegistration500DoesNotRetry(): void
    {
        $this->writeSingleJobSpec();
        file_put_contents($this->root . '/supervisor/supervisord.conf', "[program:cron]\ncommand=cron -f\n");
        $slept = [];
        $calls = 0;
        $transport = self::transport(static function () use (&$calls): array {
            $calls++;

            return ['code' => 500, 'body' => '{"message":"boom"}', 'headers' => []];
        });
        $installer = $this->installer($transport, static function (int $seconds) use (&$slept): void {
            $slept[] = $seconds;
        });
        try {
            $installer->install();
            self::fail('expected server error');
        } catch (SiteHostInstallException $exception) {
            self::assertStringContainsString('HTTP 500', $exception->getMessage());
        }
        self::assertSame(1, $calls);
        self::assertSame([], $slept);
    }

    /**
     * @return list<array{slug: string, crontab: string, timezone: string, command: string, marginSeconds: ?int, maxRuntimeSeconds: ?int}>
     */
    private function jobs(): array
    {
        return SiteHostInstaller::parseSpec((string) json_encode([
            'jobs' => [
                [
                    'slug' => 'process-job-queue',
                    'crontab' => '* * * * *',
                    'timezone' => 'Pacific/Auckland',
                    'maxRuntimeSeconds' => 55,
                    'marginSeconds' => 120,
                    'command' => 'cd /container/application && vendor/bin/sake dev/tasks/ProcessJobQueueTask',
                ],
                [
                    'slug' => 'sync-careers',
                    'crontab' => '0 1 * * *',
                    'timezone' => 'Pacific/Auckland',
                    'command' => 'cd /container/application && vendor/bin/sake dev/tasks/SyncCareersDataTask w=1',
                ],
            ],
        ], JSON_THROW_ON_ERROR));
    }

    private function writeSpec(): void
    {
        file_put_contents(
            $this->root . '/app/talaria/sitehost/monitors.json',
            json_encode(['jobs' => [
                [
                    'slug' => 'process-job-queue',
                    'crontab' => '* * * * *',
                    'timezone' => 'Pacific/Auckland',
                    'command' => 'cd /container/application && vendor/bin/sake dev/tasks/ProcessJobQueueTask',
                ],
                [
                    'slug' => 'sync-careers',
                    'crontab' => '0 1 * * *',
                    'timezone' => 'Pacific/Auckland',
                    'command' => 'cd /container/application && vendor/bin/sake dev/tasks/SyncCareersDataTask w=1',
                ],
            ]], JSON_THROW_ON_ERROR),
        );
    }

    private function writeSingleJobSpec(): void
    {
        file_put_contents(
            $this->root . '/app/talaria/sitehost/monitors.json',
            json_encode(['jobs' => [[
                'slug' => 'process-job-queue',
                'crontab' => '* * * * *',
                'timezone' => 'Pacific/Auckland',
                'command' => 'cd /container/application && vendor/bin/sake dev/tasks/ProcessJobQueueTask',
            ]]], JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param callable(): array{code: int, body: string, headers: array<string, string>} $handler
     */
    private static function transport(callable $handler): CheckInTransport
    {
        return new class ($handler) implements CheckInTransport {
            /**
             * @param callable(): array{code: int, body: string, headers: array<string, string>} $handler
             */
            public function __construct(private $handler)
            {
            }

            public function post(string $url, string $apiKey, string $json): array
            {
                return ($this->handler)();
            }
        };
    }

    private function installer(
        CheckInTransport $transport,
        ?callable $sleep = null,
        ?callable $emit = null,
    ): SiteHostInstaller {
        return new SiteHostInstaller(
            $this->root . '/app',
            $this->root . '/app/talaria/sitehost/monitors.json',
            $this->root . '/cron/crontab',
            $this->root . '/supervisor/supervisord.conf',
            $this->root . '/app/.talaria-monitor-tokens',
            'https://ingest.newtalaria.com',
            \Talaria\Credential::example(),
            $transport,
            false,
            $sleep,
            $emit,
        );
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
