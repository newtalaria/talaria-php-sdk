<?php

declare(strict_types=1);

namespace Talaria\SilverStripe;

use SilverStripe\Core\Config\Configurable;
use Talaria\Config as SdkConfig;

/**
 * YAML / env-backed configuration for the Silverstripe adapter.
 *
 * Prefer environment variables:
 * - TALARIA_API_KEY
 * - TALARIA_URL (optional; otherwise the SDK derives https://ingest-<cell>.newtalaria.com)
 * - TALARIA_BROWSER_API_KEY (optional publishable tal_pk_ key for browser inject; config key browser_api_key)
 * - TALARIA_RELEASE (optional)
 * - TALARIA_COMMIT_SHA (optional)
 */
class Config
{
    use Configurable;

    /**
     * @return array<string, mixed>
     */
    public static function toClientOptions(): array
    {
        $cfg = static::config();

        $url = self::resolveString($cfg->get('url') ?? '');
        $apiKey = self::resolveString($cfg->get('apiKey') ?? '');
        $release = self::resolveString($cfg->get('release') ?? '');
        $commitSha = self::resolveString($cfg->get('commitSha') ?? '');
        $service = self::resolveString($cfg->get('service') ?? '');

        if ($url === '') {
            $url = self::env('TALARIA_URL');
        }
        if ($apiKey === '') {
            $apiKey = self::env('TALARIA_API_KEY');
        }
        if ($release === '') {
            $release = self::env('TALARIA_RELEASE');
        }
        if ($commitSha === '') {
            $commitSha = self::env('TALARIA_COMMIT_SHA');
        }

        $options = [
            'apiKey' => $apiKey,
            'maxBatchSize' => (int) ($cfg->get('maxBatchSize') ?? 50),
            'flushIntervalMs' => (int) ($cfg->get('flushIntervalMs') ?? 2000),
            'sampleRate' => (float) ($cfg->get('sampleRate') ?? 1.0),
            'minLevel' => self::minLevel(),
            'enforceDefaultLevel' => self::enforceDefaultLevel(),
            'defaultIntegrations' => true,
            'enableTracing' => self::enableTracing(),
            'enableAnalytics' => self::enableAnalytics(),
            'ignoreErrors' => self::stringList($cfg->get('ignoreErrors')),
            'ignoreUrls' => self::stringList($cfg->get('ignoreUrls')),
        ];

        if (self::tracesSampleRateProvided()) {
            $options['tracesSampleRate'] = self::tracesSampleRate();
        }

        if ($url !== '') {
            $options['url'] = $url;
        }

        if ($release !== '') {
            $options['release'] = $release;
        }
        if ($commitSha !== '') {
            $options['commitSha'] = $commitSha;
        }

        if ($service !== '') {
            $options['serviceName'] = $service;
        }

        $tags = [];
        if ($service !== '') {
            $tags['service'] = $service;
        }
        $yamlTags = $cfg->get('tags');
        if (is_array($yamlTags)) {
            $tags = array_merge($tags, $yamlTags);
        }
        if ($tags !== []) {
            $options['tags'] = SdkConfig::normalizeTags($tags);
        }

        $loggers = self::loggers();
        if ($loggers !== []) {
            $options['loggers'] = $loggers;
        }

        return $options;
    }

    /**
     * Browser SDK init payload for Requirements injection, or null when disabled / misconfigured.
     *
     * @param array<string, string> $extraTags CMS/frontend-only tags (e.g. ss.section)
     * @return array<string, mixed>|null
     */
    public static function toBrowserOptions(string $runtimeTag, array $extraTags = []): ?array
    {
        $options = self::toClientOptions();
        $apiKey = self::resolveBrowserApiKey();
        $url = self::resolveBrowserUrl($options, $apiKey);

        if ($url === '' || $apiKey === '') {
            return null;
        }

        $tags = [
            'platform' => 'web',
            'runtime' => $runtimeTag,
        ];

        $runtimeVersion = FrameworkVersion::resolve();
        if ($runtimeVersion !== null) {
            $tags['runtime_version'] = $runtimeVersion;
        }

        $tags = array_merge($tags, RequestTags::collect());

        $service = self::resolveString(static::config()->get('service') ?? '');
        if ($service !== '') {
            $tags['service'] = $service;
        }

        $browserTags = static::config()->get('browserTags');
        if (is_array($browserTags)) {
            $tags = array_merge($tags, $browserTags);
        }

        if ($extraTags !== []) {
            $tags = array_merge($tags, $extraTags);
        }

        $browser = [
            'url' => $url,
            'apiKey' => $apiKey,
            'minLevel' => self::minLevel(),
            'enforceDefaultLevel' => self::enforceDefaultLevel(),
            'publicAnalytics' => $runtimeTag === 'silverstripe-frontend',
            'tags' => SdkConfig::withoutPhpRuntimeTags(SdkConfig::normalizeTags($tags)),
            'inlineStylesheet' => self::resolveInlineStylesheet($runtimeTag),
            'captureFailedRequests' => self::resolveCaptureFailedRequests(),
            'failedRequestStatusCodes' => self::resolveFailedRequestStatusCodes($runtimeTag),
            'ignoreErrors' => self::stringList(static::config()->get('browserIgnoreErrors')),
            'ignoreUrls' => self::stringList(static::config()->get('browserIgnoreUrls')),
        ];

        $loggers = self::loggers();
        if ($loggers !== []) {
            $browser['loggers'] = $loggers;
        }

        if (!empty($options['release']) && is_string($options['release'])) {
            $browser['release'] = $options['release'];
        }
        if (!empty($options['commitSha']) && is_string($options['commitSha'])) {
            $browser['commitSha'] = $options['commitSha'];
        }
        if (!empty($options['serviceName']) && is_string($options['serviceName'])) {
            $browser['serviceName'] = $options['serviceName'];
        }

        $userId = self::currentMemberUserId();
        if ($userId !== null) {
            $browser['userId'] = $userId;
        }

        return $browser;
    }

    /**
     * Browser URL: TALARIA_URL / yaml url, otherwise derived from the publishable key's cell.
     *
     * @param array<string, mixed> $clientOptions
     */
    private static function resolveBrowserUrl(array $clientOptions, string $apiKey): string
    {
        $url = is_string($clientOptions['url'] ?? null) ? $clientOptions['url'] : '';
        if ($url !== '') {
            return rtrim($url, '/');
        }
        if ($apiKey === '') {
            return '';
        }
        try {
            return \Talaria\Credential::parseApiKey($apiKey)->ingestUrl();
        } catch (\InvalidArgumentException) {
            return '';
        }
    }

    /**
     * Browser API key: config key `browser_api_key` / TALARIA_BROWSER_API_KEY.
     * It must be a publishable tal_pk_ key. The server tal_sk_ key is never injected.
     */
    private static function resolveBrowserApiKey(): string
    {
        $browserKey = self::resolveString(static::config()->get('browser_api_key') ?? '');
        if ($browserKey === '') {
            $browserKey = self::env('TALARIA_BROWSER_API_KEY');
        }
        if ($browserKey === '' || !\Talaria\Credential::isPublishableKey($browserKey)) {
            return '';
        }

        return $browserKey;
    }

    /**
     * CMS admin defaults to inlining same-origin CSS; frontend stays false unless YAML overrides.
     */
    private static function resolveInlineStylesheet(string $runtimeTag): bool
    {
        $override = static::config()->get('browserInlineStylesheet');
        if ($override !== null) {
            return (bool) $override;
        }

        return $runtimeTag === 'silverstripe-cms';
    }

    private static function resolveCaptureFailedRequests(): bool
    {
        $value = static::config()->get('browserCaptureFailedRequests');

        return $value === null ? true : (bool) $value;
    }

    /**
     * CMS promotes 4xx+5xx (GridField/PJAX 404s); frontend keeps SDK default 5xx unless YAML overrides.
     *
     * @return list<array{0: int, 1: int}|int>
     */
    private static function resolveFailedRequestStatusCodes(string $runtimeTag): array
    {
        $override = static::config()->get('browserFailedRequestStatusCodes');
        if (is_array($override) && $override !== []) {
            return array_values($override);
        }

        if ($runtimeTag === 'silverstripe-cms') {
            return [[400, 599]];
        }

        return [[500, 599]];
    }

    /**
     * Published npm version of @newtalaria/browser to load from jsDelivr.
     *
     * @see https://www.npmjs.com/package/@newtalaria/browser
     */
    public static function browserSdkVersion(): string
    {
        $version = static::config()->get('browserSdkVersion') ?? '0.6.0';
        if (!is_string($version) || $version === '') {
            return '0.6.0';
        }

        // Allow semver and npm tags like 0.6.0 or latest (prefer exact semver).
        if (preg_match('/^[a-zA-Z0-9._~+%-]+$/', $version) !== 1) {
            return '0.6.0';
        }

        return $version;
    }

    public static function enableBrowserCms(): bool
    {
        $value = static::config()->get('enableBrowserCms');

        return $value === null ? true : (bool) $value;
    }

    public static function enableBrowserFrontend(): bool
    {
        $value = static::config()->get('enableBrowserFrontend');

        return $value === null ? true : (bool) $value;
    }

    public static function minLevel(): string
    {
        $level = static::config()->get('minLevel') ?? 'warning';

        return is_string($level) && $level !== '' ? $level : 'warning';
    }

    /**
     * When true, scoped Talaria loggers cannot go below {@see minLevel()}.
     * Default false — named/scoped overrides may be more verbose than the default.
     */
    public static function enforceDefaultLevel(): bool
    {
        $value = static::config()->get('enforceDefaultLevel');

        return $value === null ? false : (bool) $value;
    }

    /**
     * Named logger presets for Approach B (`Talaria::logger('name')`).
     *
     * @return array<string, array{minLevel?: string, tags?: array<string, string>}>
     */
    public static function loggers(): array
    {
        $raw = static::config()->get('loggers');

        return SdkConfig::normalizeLoggers(is_array($raw) ? $raw : []);
    }

    /**
     * Product analytics for the PHP client and the public-page browser inject.
     * Off until YAML `enableAnalytics: true` or `TALARIA_ENABLE_ANALYTICS=true`.
     */
    public static function enableAnalytics(): bool
    {
        $env = self::env('TALARIA_ENABLE_ANALYTICS');
        if ($env !== '') {
            return self::resolveBool($env, false);
        }

        return self::resolveBool(static::config()->get('enableAnalytics'), false);
    }

    /**
     * Current Member id when a user is logged in — used for PHP analytics identity
     * and browser `userId`.
     */
    public static function currentMemberUserId(): ?string
    {
        return self::resolveMemberUserId();
    }

    public static function enableTracing(): bool
    {
        $env = self::env('TALARIA_ENABLE_TRACING');
        if ($env !== '') {
            return self::resolveBool($env, false);
        }

        return self::resolveBool(static::config()->get('enableTracing'), false);
    }

    public static function tracesSampleRate(): float
    {
        $env = self::env('TALARIA_TRACES_SAMPLE_RATE');
        if ($env !== '') {
            return max(0.0, min(1.0, (float) $env));
        }

        $yaml = static::config()->get('tracesSampleRate');
        if ($yaml !== null && $yaml !== '') {
            return max(0.0, min(1.0, (float) $yaml));
        }

        return self::enableTracing() ? 0.1 : 0.0;
    }

    public static function tracesSampleRateProvided(): bool
    {
        if (self::env('TALARIA_TRACES_SAMPLE_RATE') !== '') {
            return true;
        }

        $yaml = static::config()->get('tracesSampleRate');

        return $yaml !== null && $yaml !== '';
    }

    private static function resolveBool(mixed $value, bool $default): bool
    {
        if ($value === null || $value === '') {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (bool) $value;
        }
        if (is_string($value)) {
            $resolved = self::resolveString($value);
            if ($resolved === '') {
                $resolved = $value;
            }

            return in_array(strtolower($resolved), ['1', 'true', 'yes', 'on'], true);
        }

        return (bool) $value;
    }

    private static function resolveMemberUserId(): ?string
    {
        if (!class_exists(\SilverStripe\Security\Security::class)) {
            return null;
        }

        try {
            $member = \SilverStripe\Security\Security::getCurrentUser();
            if ($member !== null && isset($member->ID) && (string) $member->ID !== '') {
                return (string) $member->ID;
            }
        } catch (\Throwable) {
            // ignore
        }

        return null;
    }

    private static function env(string $key): string
    {
        // Prefer Silverstripe's Environment so .env values loaded via
        // Environment::setEnv() are visible (plain getenv() often is not).
        if (class_exists(\SilverStripe\Core\Environment::class)) {
            $value = \SilverStripe\Core\Environment::getEnv($key);
            if (is_string($value) && $value !== '') {
                return $value;
            }
            if (is_scalar($value) && $value !== false) {
                return (string) $value;
            }
        }

        $value = getenv($key);

        return is_string($value) ? $value : '';
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
                $out[] = $item;
            }
        }

        return $out;
    }

    private static function resolveString(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }

        // Silverstripe env placeholder style: `TALARIA_URL`
        if (preg_match('/^`([A-Z0-9_]+)`$/', $value, $matches) === 1) {
            return self::env($matches[1]);
        }

        return $value;
    }
}
