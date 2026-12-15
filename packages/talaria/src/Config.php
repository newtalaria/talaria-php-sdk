<?php

declare(strict_types=1);

namespace Talaria;

/**
 * Immutable SDK configuration.
 */
final class Config
{
    /**
     * False when the key is missing or invalid, or an init option is bad.
     * A disabled config builds a no-op client that sends nothing.
     */
    public readonly bool $enabled;
    /** Why Talaria is disabled, safe to log (at most 8 key characters). */
    public readonly ?string $disabledReason;
    /** Empty when disabled. */
    public readonly string $url;
    /** Empty when disabled. */
    public readonly string $apiKey;
    public readonly ?string $release;
    /** OTel service.name on events, analytics and spans (K-1). TALARIA_SERVICE_NAME, OTEL_SERVICE_NAME, then 'php'. */
    public readonly string $serviceName;
    /** OTel service.version on events, analytics and spans. TALARIA_SERVICE_VERSION, then the release. */
    public readonly ?string $serviceVersion;
    public readonly ?string $commitSha;
    public readonly ?string $releaseRefKind;
    public float $sampleRate;
    public readonly int $maxBatchSize;
    public readonly int $flushIntervalMs;
    public readonly bool $defaultIntegrations;
    public readonly ?string $userId;
    public readonly ?string $anonymousId;
    public readonly ?string $sessionId;
    /** @var array<string, string> */
    public readonly array $tags;
    public readonly float $httpTimeoutSeconds;
    /**
     * Default / root minimum severity for unset scopes and direct client captures.
     * Scoped loggers may set their own level, lower or higher.
     */
    public readonly SeverityLevel $minLevel;
    /**
     * Named logger presets: name → { minLevel?, tags? }.
     *
     * @var array<string, array{minLevel?: string|SeverityLevel, tags?: array<string, string>}>
     */
    public readonly array $loggers;
    /** @var (callable(array<string, mixed>, array<string, mixed>): (?array<string, mixed>))|null */
    public readonly mixed $beforeSend;
    /** @var list<string> */
    public readonly array $ignoreErrors;
    /** @var list<string> */
    public readonly array $ignoreUrls;
    /**
     * Extra key names for the default scrubber (on top of password, token,
     * secret, authorization, cookie and card fields).
     *
     * @var list<string>
     */
    public readonly array $scrubFields;
    /**
     * Tracing is off until this is true or {@see $tracesSampleRate} > 0.
     */
    public bool $enableTracing;
    /**
     * Head-based sample rate for successful transactions. Error transactions
     * are always kept. Default 0.1 when tracing is enabled and the option is omitted.
     */
    public float $tracesSampleRate;
    /**
     * Product analytics (`track` / `identify` / `page`). Default on for plain PHP
     * (every call is explicit — no autocapture). Framework adapters such as
     * Silverstripe pass `false` until YAML / `TALARIA_ENABLE_ANALYTICS` is on.
     */
    public bool $enableAnalytics;
    /**
     * Feature flags (`boolVariation` / …). Set from `flags.enabled` in getConfig.
     */
    public bool $enableFlags;

    /**
     * @param array{
     *   url?: string,
     *   apiKey?: string|null,
     *   release?: string|null,
     *   serviceName?: string|null,
     *   serviceVersion?: string|null,
     *   commitSha?: string|null,
     *   sampleRate?: float|int,
     *   maxBatchSize?: int,
     *   flushIntervalMs?: int,
     *   defaultIntegrations?: bool,
     *   userId?: string|null,
     *   anonymousId?: string|null,
     *   sessionId?: string|null,
     *   tags?: array<string, string>,
     *   httpTimeoutSeconds?: float|int,
     *   minLevel?: string|SeverityLevel,
     *   loggers?: array<string, array{minLevel?: string|SeverityLevel, tags?: array<string, string>}>,
     *   beforeSend?: callable|null,
     *   ignoreErrors?: list<string>,
     *   ignoreUrls?: list<string>,
     *   scrubFields?: list<string>,
     *   enableTracing?: bool,
     *   tracesSampleRate?: float|int,
     *   enableAnalytics?: bool,
     * } $options
     */
    public function __construct(array $options, ?string $disabledReason = null)
    {
        $url = $options['url'] ?? null;
        if (!is_string($url) || trim($url) === '') {
            $url = self::getEnv('TALARIA_URL') ?? '';
        }
        $resolvedKey = '';
        if ($disabledReason === null) {
            [$resolvedKey, $url, $disabledReason] = self::resolveCredential($options['apiKey'] ?? null, $url);
        }

        $beforeSend = $options['beforeSend'] ?? null;
        if ($beforeSend !== null && !is_callable($beforeSend)) {
            $beforeSend = null;
            $disabledReason ??= '[Talaria] The beforeSend option is not callable. Talaria is disabled.';
        }

        $this->enabled = $disabledReason === null;
        $this->disabledReason = $disabledReason;
        $this->url = $this->enabled ? rtrim($url, '/') : '';
        $this->apiKey = $this->enabled ? $resolvedKey : '';
        $identity = ReleaseIdentity::resolve(
            isset($options['release']) && is_string($options['release']) ? $options['release'] : null,
            isset($options['commitSha']) && is_string($options['commitSha']) ? $options['commitSha'] : null,
            ReleaseIdentity::environment(),
        );
        $this->release = $identity['release'];
        $this->serviceName = ServiceField::normalize($options['serviceName'] ?? null)
            ?? ServiceField::normalize(self::getEnv('TALARIA_SERVICE_NAME'))
            ?? ServiceField::normalize(self::getEnv('OTEL_SERVICE_NAME'))
            ?? 'php';
        $this->serviceVersion = ServiceField::normalize($options['serviceVersion'] ?? null)
            ?? ServiceField::normalize(self::getEnv('TALARIA_SERVICE_VERSION'))
            ?? ServiceField::normalize($this->release);
        $this->commitSha = $identity['commitSha'];
        $this->releaseRefKind = $identity['releaseRefKind'];
        $this->maxBatchSize = max(1, (int) ($options['maxBatchSize'] ?? 50));
        $this->flushIntervalMs = max(0, (int) ($options['flushIntervalMs'] ?? 2000));
        $this->defaultIntegrations = (bool) ($options['defaultIntegrations'] ?? true);
        $this->userId = isset($options['userId']) && is_string($options['userId']) && $options['userId'] !== ''
            ? $options['userId']
            : null;
        $this->anonymousId = isset($options['anonymousId']) && is_string($options['anonymousId']) && $options['anonymousId'] !== ''
            ? $options['anonymousId']
            : null;
        $this->sessionId = isset($options['sessionId']) && is_string($options['sessionId']) && $options['sessionId'] !== ''
            ? $options['sessionId']
            : null;
        
        $otelTags = self::parseOtelResourceAttributes();
        $configTags = self::normalizeTags($options['tags'] ?? []);
        $this->tags = array_merge($otelTags, $configTags);
        
        $this->httpTimeoutSeconds = max(0.5, (float) ($options['httpTimeoutSeconds'] ?? 3.0));

        $minLevelRaw = $options['minLevel'] ?? SeverityLevel::Debug;
        $this->minLevel = SeverityLevel::tryFromMixed(
            $minLevelRaw instanceof SeverityLevel ? $minLevelRaw : (string) $minLevelRaw,
        ) ?? SeverityLevel::Debug;

        $this->loggers = self::normalizeLoggers($options['loggers'] ?? []);

        $this->beforeSend = $beforeSend;
        $this->ignoreErrors = EventFilters::normalizePatterns($options['ignoreErrors'] ?? []);
        $this->ignoreUrls = EventFilters::normalizePatterns($options['ignoreUrls'] ?? []);
        $scrubFields = is_array($options['scrubFields'] ?? null) ? $options['scrubFields'] : [];
        $this->scrubFields = array_values(array_filter($scrubFields, static fn ($f): bool => is_string($f) && trim($f) !== ''));

        $this->sampleRate = 1.0;
        $this->enableTracing = false;
        $this->tracesSampleRate = 0.0;
        $this->enableAnalytics = false;
        $this->enableFlags = false;
        unset($options['enableTracing'], $options['tracesSampleRate'], $options['enableAnalytics'], $options['sampleRate']);
    }

    /**
     * Parse the key and resolve the ingest URL. Never throws.
     *
     * @return array{0: string, 1: string, 2: ?string} [key, url, disabledReason]
     */
    private static function resolveCredential(mixed $apiKey, string $url): array
    {
        if (!is_string($apiKey) || trim($apiKey) === '') {
            return ['', $url, '[Talaria] No API key is set (TALARIA_API_KEY). Talaria is disabled.'];
        }
        $preview = FailSafe::keyPreview($apiKey);
        try {
            $credential = Credential::parseApiKey($apiKey);
        } catch (\InvalidArgumentException $e) {
            return ['', $url, "[Talaria] The API key ({$preview}) is invalid: {$e->getMessage()} Talaria is disabled."];
        }
        if (trim($url) === '') {
            try {
                $url = $credential->ingestUrl();
            } catch (\InvalidArgumentException $e) {
                return ['', '', "[Talaria] The API key ({$preview}) has no ingest host: {$e->getMessage()} Talaria is disabled."];
            }
        }
        if ($credential->isPublishable()) {
            Credential::warnPublishableOnce();
        }

        return [$credential->value, $url, null];
    }

    /**
     * @param array<string, mixed> $document
     */
    public function applySdkDocument(array $document): void
    {
        if (!$this->enabled) {
            return;
        }
        if (($document['schemaVersion'] ?? 1) !== 1) {
            return;
        }
        if (($document['unchanged'] ?? false) === true) {
            return;
        }
        if (($document['active'] ?? true) === false) {
            $this->enableTracing = false;
            $this->tracesSampleRate = 0.0;
            $this->enableAnalytics = false;
            $this->enableFlags = false;
            $this->sampleRate = 0.0;

            return;
        }
        $events = is_array($document['events'] ?? null) ? $document['events'] : [];
        $rate = $events['sampleRate'] ?? null;
        $this->sampleRate = is_numeric($rate) ? max(0.0, min(1.0, (float) $rate)) : 1.0;
        $tracing = is_array($document['tracing'] ?? null) ? $document['tracing'] : [];
        $this->enableTracing = ($tracing['enabled'] ?? false) === true;
        $this->tracesSampleRate = $this->enableTracing && is_numeric($tracing['tracesSampleRate'] ?? null)
            ? max(0.0, min(1.0, (float) $tracing['tracesSampleRate']))
            : 0.0;
        $analytics = is_array($document['analytics'] ?? null) ? $document['analytics'] : [];
        $this->enableAnalytics = ($analytics['enabled'] ?? false) === true;
        $flags = is_array($document['flags'] ?? null) ? $document['flags'] : [];
        $this->enableFlags = ($flags['enabled'] ?? false) === true;
    }

    /**
     * @param mixed $loggers
     * @return array<string, array{minLevel?: string|SeverityLevel, tags?: array<string, string>}>
     */
    public static function normalizeLoggers(mixed $loggers): array
    {
        if (!is_array($loggers)) {
            return [];
        }

        $normalized = [];
        foreach ($loggers as $name => $preset) {
            if (!is_string($name) || $name === '' || !is_array($preset)) {
                continue;
            }
            $entry = [];
            if (array_key_exists('minLevel', $preset)) {
                $entry['minLevel'] = $preset['minLevel'] instanceof SeverityLevel
                    ? $preset['minLevel']
                    : (string) $preset['minLevel'];
            }
            if (isset($preset['tags']) && is_array($preset['tags'])) {
                $entry['tags'] = self::normalizeTags($preset['tags']);
            }
            $normalized[$name] = $entry;
        }

        return $normalized;
    }

    public function shouldSample(): bool
    {
        if ($this->sampleRate >= 1.0) {
            return true;
        }
        if ($this->sampleRate <= 0.0) {
            return false;
        }

        return (mt_rand() / mt_getrandmax()) <= $this->sampleRate;
    }

    /**
     * @param array<string, mixed> $tags
     * @return array<string, string>
     */
    public static function normalizeTags(array $tags): array
    {
        $normalized = [];
        foreach ($tags as $key => $value) {
            if (!is_string($key) || $key === '') {
                continue;
            }
            if (is_scalar($value) || $value instanceof \Stringable) {
                $normalized[$key] = (string) $value;
            }
        }

        return $normalized;
    }

    /**
     * Drop PHP-runtime keys that must never appear on browser init tags.
     *
     * @param array<string, string> $tags
     * @return array<string, string>
     */
    public static function withoutPhpRuntimeTags(array $tags): array
    {
        unset($tags['cli'], $tags['php.version']);
        if (($tags['platform'] ?? '') === 'php') {
            unset($tags['platform']);
        }

        return $tags;
    }

    /**
     * Parse OTEL_RESOURCE_ATTRIBUTES and OTEL_SERVICE_NAME per OTel env spec.
     * Precedence: TALARIA_* > OTEL_* > default.
     *
     * @return array<string, string>
     */
    private static function parseOtelResourceAttributes(): array
    {
        $tags = [];

        // OTEL_SERVICE_NAME has lower priority than TALARIA_SERVICE_NAME
        $otelServiceName = self::getEnv('OTEL_SERVICE_NAME');
        if ($otelServiceName !== null && $otelServiceName !== '') {
            $tags['service.name'] = $otelServiceName;
        }

        // Parse OTEL_RESOURCE_ATTRIBUTES (key=value,key=value format)
        $resourceAttrs = self::getEnv('OTEL_RESOURCE_ATTRIBUTES');
        if ($resourceAttrs !== null && $resourceAttrs !== '') {
            $pairs = explode(',', $resourceAttrs);
            foreach ($pairs as $pair) {
                $pair = trim($pair);
                if ($pair === '') {
                    continue;
                }
                $parts = explode('=', $pair, 2);
                if (count($parts) === 2) {
                    $key = trim($parts[0]);
                    $value = trim($parts[1]);
                    if ($key !== '' && $value !== '') {
                        $tags[$key] = $value;
                    }
                }
            }
        }

        return $tags;
    }

    /**
     * Get environment variable with fallback chain.
     */
    private static function getEnv(string $key): ?string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);
        return is_string($value) && $value !== '' ? $value : null;
    }
}
