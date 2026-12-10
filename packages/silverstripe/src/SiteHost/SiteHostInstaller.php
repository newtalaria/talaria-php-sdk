<?php

declare(strict_types=1);

namespace Talaria\SilverStripe\SiteHost;

use Talaria\Monitor\MonitorCheckIn;

/**
 * Reconciles SiteHost crontab check-ins and the supervisord probe.
 * Cron runs jobs via vendor/bin/talaria-cron-run. The deploy action owns the log collector.
 */
final class SiteHostInstaller
{
    public const CRON_BEGIN = '# talaria-sitehost begin';

    public const CRON_END = '# talaria-sitehost end';

    public const PROBE_BEGIN = '# talaria-sitehost-probe';

    public const PROBE_END = '# end-talaria-sitehost-probe';

    public function __construct(
        private readonly string $appPath,
        private readonly string $specPath,
        private readonly string $cronPath,
        private readonly string $supervisorPath,
        private readonly string $tokenPath,
        private readonly string $url,
        private readonly string $apiKey,
        private readonly CheckInTransport $transport,
        private readonly bool $probeOnly = false,
        private $sleep = null,
        private $emit = null,
    ) {
    }

    /**
     * @param list<string> $argv
     */
    public static function main(array $argv): int
    {
        if (($argv[1] ?? '') !== 'install') {
            fwrite(STDERR, "Usage: talaria-sitehost install\n");

            return 1;
        }
        try {
            self::fromEnvironment(
                null,
                null,
                static function (string $line): void {
                    fwrite(STDERR, $line . "\n");
                },
            )->install();
        } catch (SiteHostInstallException $exception) {
            fwrite(STDERR, $exception->getMessage() . "\n");

            return 1;
        }

        return 0;
    }

    public static function fromEnvironment(
        ?CheckInTransport $transport = null,
        ?callable $sleep = null,
        ?callable $emit = null,
    ): self
    {
        $app = rtrim((string) getenv('SITEHOST_APP_PATH'), '/');
        if ($app === '') {
            throw new SiteHostInstallException('SITEHOST_APP_PATH is required');
        }

        $apiKey = trim((string) (getenv('TALARIA_API_KEY') ?: ''));
        $url = trim((string) (getenv('TALARIA_URL') ?: ''));
        if ($url === '' && $apiKey !== '') {
            try {
                $url = \Talaria\Credential::parseApiKey($apiKey)->ingestUrl();
            } catch (\InvalidArgumentException $exception) {
                throw new SiteHostInstallException($exception->getMessage());
            }
        }

        return new self(
            $app,
            $app . '/talaria/sitehost/monitors.json',
            (string) (getenv('SITEHOST_CRONTAB') ?: '/container/crontabs/crontab'),
            (string) (getenv('SITEHOST_SUPERVISORD') ?: '/container/config/supervisord.conf'),
            $app . '/.talaria-monitor-tokens',
            $url,
            $apiKey,
            $transport ?? new PhpStreamCheckInTransport(),
            getenv('TALARIA_INSTALL_PROBE') === 'true',
            $sleep,
            $emit,
        );
    }

    public function install(): void
    {
        $hasSpec = is_file($this->specPath);
        if (!$hasSpec && !$this->probeOnly) {
            return;
        }
        if (!is_file($this->supervisorPath)) {
            throw new SiteHostInstallException(
                'supervisord config is missing at ' . $this->supervisorPath,
            );
        }

        $jobs = [];
        if ($hasSpec) {
            $raw = file_get_contents($this->specPath);
            if (!is_string($raw)) {
                throw new SiteHostInstallException('Could not read ' . $this->specPath);
            }
            $jobs = self::parseSpec($raw);
        }

        if ($jobs !== []) {
            $baseUrl = rtrim($this->url, '/');
            self::assertApiKey($this->apiKey);
            $jobSlugs = array_map(static fn (array $job): string => $job['slug'], $jobs);
            $tokens = $this->readTokens($jobSlugs);
            foreach ($jobs as $job) {
                $slug = $job['slug'];
                if (($tokens[$slug] ?? '') !== '') {
                    continue;
                }
                $tokens[$slug] = $this->register($job, $baseUrl);
                $this->writeTokens($this->tokensForJobs($jobs, $tokens));
            }
            $existing = is_file($this->cronPath) ? (string) file_get_contents($this->cronPath) : '';
            self::writeCronEnvSnapshot($this->appPath);
            $cron = self::reconcileCrontab($existing, $jobs, $baseUrl, $tokens, $this->appPath);
            $this->atomicWrite($this->cronPath, $cron, 0644);
        }

        $supervisor = self::reconcileSupervisor(
            (string) file_get_contents($this->supervisorPath),
            $this->appPath,
        );
        $this->atomicWrite($this->supervisorPath, $supervisor, 0644);
    }

    /**
     * @return list<array{slug: string, crontab: string, timezone: string, command: string, marginSeconds: ?int, maxRuntimeSeconds: ?int}>
     */
    public static function parseSpec(string $raw): array
    {
        try {
            $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new SiteHostInstallException('monitors.json is not valid JSON: ' . $exception->getMessage());
        }
        if (!is_array($decoded) || !isset($decoded['jobs']) || !is_array($decoded['jobs'])) {
            throw new SiteHostInstallException('monitors.json needs a jobs array');
        }
        if ($decoded['jobs'] === []) {
            throw new SiteHostInstallException('monitors.json jobs array is empty');
        }

        $jobs = [];
        $seen = [];
        foreach ($decoded['jobs'] as $index => $job) {
            if (!is_array($job)) {
                throw new SiteHostInstallException('monitors.json job ' . $index . ' must be an object');
            }
            $slug = self::requireString($job, 'slug', $index);
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,80}$/', $slug) !== 1) {
                throw new SiteHostInstallException('monitors.json slug is invalid: ' . $slug);
            }
            if (isset($seen[$slug])) {
                throw new SiteHostInstallException('monitors.json repeats slug ' . $slug);
            }
            $seen[$slug] = true;
            $crontab = self::requireString($job, 'crontab', $index);
            self::assertCrontab($crontab, $slug);
            $command = self::requireString($job, 'command', $index);
            self::assertCommand($command, $slug);
            $timezone = isset($job['timezone']) ? self::requireString($job, 'timezone', $index) : 'UTC';
            if (preg_match('/^[A-Za-z0-9_+\-\/]{1,64}$/', $timezone) !== 1) {
                throw new SiteHostInstallException('monitors.json timezone is invalid for ' . $slug);
            }
            $jobs[] = [
                'slug' => $slug,
                'crontab' => $crontab,
                'timezone' => $timezone,
                'command' => $command,
                'marginSeconds' => self::optionalInt($job, 'marginSeconds', $slug),
                'maxRuntimeSeconds' => self::optionalInt($job, 'maxRuntimeSeconds', $slug),
            ];
        }

        return $jobs;
    }

    /**
     * @param list<array{slug: string, crontab: string, command: string}> $jobs
     * @param array<string, string> $tokens
     */
    public static function reconcileCrontab(
        string $existing,
        array $jobs,
        string $baseUrl,
        array $tokens,
        string $appPath,
    ): string {
        $baseUrl = rtrim($baseUrl, '/');
        $lines = self::splitLines($existing);
        $lines = self::stripManagedCron($lines);
        $lines = self::retireLegacy($lines, $jobs);
        $block = [self::CRON_BEGIN];
        foreach ($jobs as $job) {
            $token = $tokens[$job['slug']] ?? '';
            if (!\Talaria\Credential::isMonitorToken($token)) {
                throw new SiteHostInstallException('No monitor token for ' . $job['slug']);
            }
            $block[] = self::crontabLine(
                $job['crontab'],
                $job['command'],
                $token,
                $baseUrl,
                $job['slug'],
                $appPath,
            );
        }
        $block[] = self::CRON_END;
        while ($lines !== [] && trim((string) end($lines)) === '') {
            array_pop($lines);
        }
        $all = $lines === [] ? $block : array_merge($lines, [''], $block);

        return implode("\n", $all) . "\n";
    }

    public static function reconcileSupervisor(string $existing, string $appPath): string
    {
        $appPath = rtrim($appPath, '/');
        if ($appPath === '' || str_contains($appPath, "\n") || str_contains($appPath, "'")) {
            throw new SiteHostInstallException('Application path cannot be written into supervisord');
        }
        $lines = self::splitLines($existing);
        $kept = [];
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            if (trim($lines[$i]) !== self::PROBE_BEGIN) {
                $kept[] = $lines[$i];
                continue;
            }
            $end = null;
            for ($j = $i + 1; $j < $count && $j - $i <= 40; $j++) {
                if (trim($lines[$j]) === self::PROBE_END) {
                    $end = $j;
                    break;
                }
            }
            if ($end === null) {
                throw new SiteHostInstallException(
                    'supervisord probe block is missing # end-talaria-sitehost-probe',
                );
            }
            $i = $end;
        }
        while ($kept !== [] && trim((string) end($kept)) === '') {
            array_pop($kept);
        }
        $block = [
            self::PROBE_BEGIN,
            '[program:talaria-sitehost-probe]',
            'command=' . $appPath . '/vendor/bin/talaria-sitehost-probe',
            'directory=' . $appPath,
            'autostart=true',
            'autorestart=true',
            'stdout_logfile=/container/logs/talaria-sitehost-probe.log',
            'stderr_logfile=/container/logs/talaria-sitehost-probe.err',
            self::PROBE_END,
        ];
        $all = $kept === [] ? $block : array_merge($kept, [''], $block);

        return implode("\n", $all) . "\n";
    }

    /**
     * @param array{slug: string, crontab: string, timezone: string, command: string, marginSeconds: ?int, maxRuntimeSeconds: ?int} $job
     */
    private function register(array $job, string $base): string
    {
        $schedule = [
            'crontab' => $job['crontab'],
            'timezone' => $job['timezone'],
        ];
        if ($job['marginSeconds'] !== null) {
            $schedule['marginSeconds'] = $job['marginSeconds'];
        }
        if ($job['maxRuntimeSeconds'] !== null) {
            $schedule['maxRuntimeSeconds'] = $job['maxRuntimeSeconds'];
        }
        $slug = $job['slug'];
        $payload = MonitorCheckIn::payload($slug, 'ok', $schedule);
        $payload['rotateMonitorToken'] = true;
        $json = json_encode($payload);
        if (!is_string($json)) {
            throw new SiteHostInstallException('Could not encode the check-in for ' . $slug);
        }
        $url = $base . '/v1/monitors/' . rawurlencode($slug) . '/check-ins';
        $attempt = 0;
        while (true) {
            $result = $this->transport->post($url, $this->apiKey, $json);
            $token = self::monitorTokenFrom($result['body']);
            if (\Talaria\Credential::isMonitorToken($token)) {
                return $token;
            }
            if ($result['code'] === 429 && $attempt < 2) {
                $seconds = self::retryAfterSeconds($result);
                $this->emitLine(
                    'talaria: ' . $slug . ' check-in rate limited (HTTP 429); retrying in '
                    . $seconds . 's (attempt ' . ($attempt + 1) . ' of 2)',
                );
                $this->sleepSeconds($seconds);
                $attempt++;
                continue;
            }
            throw new SiteHostInstallException(
                'Check-in for ' . $job['slug'] . ' failed: HTTP ' . $result['code'] . ' ' . self::errorDetail($result['body']),
            );
        }
    }

    /**
     * @param array<string, mixed> $job
     */
    private static function requireString(array $job, string $field, int $index): string
    {
        $value = $job[$field] ?? null;
        if (!is_string($value) || trim($value) === '') {
            $slug = is_string($job['slug'] ?? null) ? $job['slug'] : (string) $index;
            throw new SiteHostInstallException('monitors.json job ' . $slug . ' needs ' . $field);
        }

        return trim($value);
    }

    /**
     * @param array<string, mixed> $job
     */
    private static function optionalInt(array $job, string $field, string $slug): ?int
    {
        if (!array_key_exists($field, $job) || $job[$field] === null || $job[$field] === '') {
            return null;
        }
        if (is_int($job[$field])) {
            return $job[$field];
        }
        if (is_string($job[$field]) && preg_match('/^\d+$/', $job[$field]) === 1) {
            return (int) $job[$field];
        }
        throw new SiteHostInstallException('monitors.json ' . $field . ' must be an integer for ' . $slug);
    }

    private static function assertCrontab(string $crontab, string $slug): void
    {
        if (str_contains($crontab, "\n") || str_contains($crontab, '#')) {
            throw new SiteHostInstallException('monitors.json crontab is invalid for ' . $slug);
        }
        $fields = preg_split('/\s+/', $crontab) ?: [];
        if (count($fields) !== 5) {
            throw new SiteHostInstallException('monitors.json crontab needs 5 fields for ' . $slug);
        }
    }

    private static function assertCommand(string $command, string $slug): void
    {
        if (str_contains($command, "\n") || str_contains($command, "\r") || str_contains($command, '#')) {
            throw new SiteHostInstallException('monitors.json command is invalid for ' . $slug);
        }
        if (str_contains($command, '%')) {
            throw new SiteHostInstallException('monitors.json command cannot contain % for ' . $slug);
        }
    }

    public static function writeCronEnvSnapshot(string $appPath): void
    {
        $appPath = rtrim($appPath, '/');
        if ($appPath === '' || str_contains($appPath, "\n") || str_contains($appPath, "'")) {
            throw new SiteHostInstallException('Application path cannot be written into .talaria-cron-env');
        }
        $path = $appPath . '/.talaria-cron-env';
        $excludeExact = [
            'PWD' => true,
            'OLDPWD' => true,
            'SHLVL' => true,
            '_' => true,
            'TERM' => true,
            'PS1' => true,
            'TALARIA_API_KEY' => true,
            'TALARIA_MONITOR_TOKEN' => true,
        ];
        $vars = getenv();
        if (!is_array($vars)) {
            $vars = [];
        }
        ksort($vars);
        $lines = [];
        foreach ($vars as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                continue;
            }
            if (isset($excludeExact[$name]) || str_starts_with($name, 'SSH_')) {
                continue;
            }
            $lines[] = 'export ' . $name . '=' . self::shellSingleQuote($value);
        }
        $body = $lines === [] ? '' : implode("\n", $lines) . "\n";
        self::atomicWriteFile($path, $body, 0600);
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $owner = @fileowner($appPath);
            if (is_int($owner) && $owner >= 0) {
                @chown($path, $owner);
            }
        }
    }

    private static function shellSingleQuote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }

    private static function assertApiKey(string $apiKey): void
    {
        try {
            $credential = \Talaria\Credential::parseApiKey($apiKey);
        } catch (\InvalidArgumentException) {
            throw new SiteHostInstallException('Set TALARIA_URL and a tal_sk_ TALARIA_API_KEY to register check-ins');
        }
        if (!$credential->isSecret()) {
            throw new SiteHostInstallException('Registering check-ins requires a tal_sk_ key with monitors:write');
        }
    }

    /**
     * @return list<string>
     */
    private static function splitLines(string $existing): array
    {
        if ($existing === '') {
            return [];
        }
        $lines = preg_split("/\r\n|\n|\r/", $existing);
        if ($lines === false) {
            return [];
        }
        if ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        return $lines;
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private static function stripManagedCron(array $lines): array
    {
        $kept = [];
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            if (trim($lines[$i]) === self::CRON_BEGIN) {
                $end = null;
                for ($j = $i + 1; $j < $count && $j - $i <= 200; $j++) {
                    if (trim($lines[$j]) === self::CRON_END) {
                        $end = $j;
                        break;
                    }
                }
                if ($end === null) {
                    throw new SiteHostInstallException('crontab block is missing # talaria-sitehost end');
                }
                $i = $end;
                continue;
            }
            if (str_contains($lines[$i], '# talaria-monitor:')) {
                continue;
            }
            $kept[] = $lines[$i];
        }

        return $kept;
    }

    /**
     * @param list<string> $lines
     * @param list<array{command: string}> $jobs
     * @return list<string>
     */
    private static function retireLegacy(array $lines, array $jobs): array
    {
        $commands = [];
        foreach ($jobs as $job) {
            $commands[] = $job['command'];
        }
        usort($commands, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $retired = [];
        foreach ($lines as $line) {
            $trim = ltrim($line);
            $active = $trim !== '' && !str_starts_with($trim, '#');
            $matches = false;
            if ($active) {
                foreach ($commands as $command) {
                    if (str_contains($line, $command)) {
                        $matches = true;
                        break;
                    }
                }
            }
            $retired[] = $matches ? '# talaria-sitehost retired ' . $line : $line;
        }

        return $retired;
    }

    private static function crontabLine(
        string $schedule,
        string $command,
        string $token,
        string $url,
        string $slug,
        string $appPath,
    ): string {
        $appPath = rtrim($appPath, '/');
        $runner = $appPath . '/vendor/bin/talaria-cron-run';

        return $schedule . ' TALARIA_APP_PATH=' . escapeshellarg($appPath)
            . ' TALARIA_MONITOR_TOKEN=' . escapeshellarg($token)
            . ' TALARIA_URL=' . escapeshellarg($url)
            . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($slug) . ' ' . escapeshellarg($command)
            . ' # talaria-monitor:' . $slug;
    }

    private static function monitorTokenFrom(string $body): string
    {
        try {
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return '';
        }
        if (!is_array($data)) {
            return '';
        }
        if (is_string($data['monitorToken'] ?? null) && $data['monitorToken'] !== '') {
            return $data['monitorToken'];
        }
        $result = $data['result'] ?? null;
        if (is_array($result) && is_string($result['monitorToken'] ?? null)) {
            return $result['monitorToken'];
        }

        return '';
    }

    private static function errorDetail(string $body): string
    {
        try {
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return substr(trim($body), 0, 300);
        }
        if (!is_array($data)) {
            return substr(trim($body), 0, 300);
        }
        $inner = $data['data'] ?? null;
        $message = '';
        if (is_array($inner) && is_string($inner['message'] ?? null)) {
            $message = $inner['message'];
        }
        if ($message === '' && is_string($data['detail'] ?? null)) {
            $message = $data['detail'];
        }
        if ($message === '' && is_string($data['code'] ?? null)) {
            $message = $data['code'];
        }
        if ($message === '' && is_string($data['message'] ?? null)) {
            $message = $data['message'];
        }
        if ($message === '') {
            $message = trim($body);
        }

        return substr($message, 0, 300);
    }

    /**
     * @param list<string> $jobSlugs
     * @return array<string, string>
     */
    private function readTokens(array $jobSlugs): array
    {
        if (!is_file($this->tokenPath)) {
            return [];
        }
        $raw = file_get_contents($this->tokenPath);
        if ($raw === false) {
            throw new SiteHostInstallException('Could not read ' . $this->tokenPath);
        }
        if (trim($raw) === '') {
            return [];
        }
        $allowedSlugs = array_fill_keys($jobSlugs, true);
        $candidates = [];
        $slugLineNumbers = [];
        $hadDrops = false;
        $lineNumber = 0;
        foreach (self::splitLines($raw) as $line) {
            $lineNumber++;
            if (trim($line) === '') {
                continue;
            }
            $trimmed = trim($line);
            $eq = strpos($trimmed, '=');
            if ($eq === false || $eq === 0) {
                $this->emitDrop($lineNumber, null, 'malformed line');
                $hadDrops = true;
                continue;
            }
            $slug = substr($trimmed, 0, $eq);
            $token = substr($trimmed, $eq + 1);
            $slugValid = preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,80}$/', $slug) === 1;
            if (!$slugValid) {
                $this->emitDrop($lineNumber, null, 'invalid slug');
                $hadDrops = true;
                continue;
            }
            if (!\Talaria\Credential::isMonitorToken($token)) {
                $this->emitDrop($lineNumber, $slug, 'invalid token');
                $hadDrops = true;
                continue;
            }
            $candidates[] = [
                'line' => $lineNumber,
                'slug' => $slug,
                'token' => $token,
            ];
            $slugLineNumbers[$slug][] = $lineNumber;
        }
        $duplicateSlugs = [];
        foreach ($slugLineNumbers as $slug => $lines) {
            if (count($lines) > 1) {
                $duplicateSlugs[$slug] = true;
            }
        }
        $tokens = [];
        foreach ($candidates as $candidate) {
            $slug = $candidate['slug'];
            if (isset($duplicateSlugs[$slug])) {
                $this->emitDrop($candidate['line'], $slug, 'duplicate slug');
                $hadDrops = true;
                continue;
            }
            if (!isset($allowedSlugs[$slug])) {
                $this->emitDrop($candidate['line'], $slug, 'stale slug');
                $hadDrops = true;
                continue;
            }
            $tokens[$slug] = $candidate['token'];
        }

        if ($hadDrops) {
            $this->writeTokens($tokens);
        }

        return $tokens;
    }

    private function emitDrop(int $lineNumber, ?string $slug, string $reason): void
    {
        $suffix = $slug !== null ? ' (slug ' . $slug . ')' : '';
        if ($reason === 'stale slug') {
            $this->emitLine(
                'talaria: dropped monitor token line ' . $lineNumber . $suffix
                . ': slug no longer in monitors.json; removed',
            );

            return;
        }
        $this->emitLine(
            'talaria: dropped monitor token line ' . $lineNumber . $suffix . ': ' . $reason . '; re-registering',
        );
    }

    private function emitLine(string $line): void
    {
        if ($this->emit !== null) {
            ($this->emit)($line);
        }
    }

    private function sleepSeconds(int $seconds): void
    {
        if ($this->sleep !== null) {
            ($this->sleep)($seconds);

            return;
        }
        sleep($seconds);
    }

    /**
     * @param array{code: int, body: string, headers: array<string, string>} $result
     */
    private static function retryAfterSeconds(array $result): int
    {
        $header = $result['headers']['retry-after'] ?? '';
        if ($header !== '' && preg_match('/^\d+$/', $header) === 1) {
            return self::sleepAfterRetryAfter((int) $header);
        }
        try {
            $data = json_decode($result['body'], true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return 61;
        }
        if (!is_array($data)) {
            return 61;
        }
        foreach (['retryAfter', 'retry-after', 'retry_after'] as $key) {
            $value = $data[$key] ?? null;
            if (is_int($value) || (is_string($value) && preg_match('/^\d+$/', $value) === 1)) {
                return self::sleepAfterRetryAfter((int) $value);
            }
        }

        return 61;
    }

    private static function sleepAfterRetryAfter(int $retryAfterSeconds): int
    {
        return max(1, min(120, $retryAfterSeconds + 1));
    }

    /**
     * @param list<array{slug: string}> $jobs
     * @param array<string, string> $tokens
     * @return array<string, string>
     */
    private function tokensForJobs(array $jobs, array $tokens): array
    {
        $kept = [];
        foreach ($jobs as $job) {
            $slug = $job['slug'];
            if (($tokens[$slug] ?? '') !== '') {
                $kept[$slug] = $tokens[$slug];
            }
        }

        return $kept;
    }

    /**
     * @param array<string, string> $tokens
     */
    private function writeTokens(array $tokens): void
    {
        $lines = [];
        foreach ($tokens as $slug => $token) {
            $lines[] = $slug . '=' . $token;
        }
        $body = $lines === [] ? '' : implode("\n", $lines) . "\n";
        $this->atomicWrite($this->tokenPath, $body, 0600);
    }

    private function atomicWrite(string $path, string $body, int $mode): void
    {
        self::atomicWriteFile($path, $body, $mode);
    }

    private static function atomicWriteFile(string $path, string $body, int $mode): void
    {
        $directory = dirname($path);
        if (!is_dir($directory)) {
            throw new SiteHostInstallException('Directory does not exist: ' . $directory);
        }
        $temporary = $directory . '/.' . basename($path) . '.talaria.tmp';
        if (file_put_contents($temporary, $body) === false) {
            throw new SiteHostInstallException('Could not write ' . $path);
        }
        chmod($temporary, $mode);
        if (!rename($temporary, $path)) {
            @unlink($temporary);
            throw new SiteHostInstallException('Could not replace ' . $path);
        }
    }
}
