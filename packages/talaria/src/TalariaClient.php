<?php

declare(strict_types=1);

namespace Talaria;

use Talaria\Analytics\Analytics;
use Talaria\Analytics\AnalyticsQueue;
use Talaria\Analytics\AnalyticsTransport;
use Talaria\Analytics\AnalyticsTransportInterface;
use Talaria\Analytics\NullAnalyticsTransport;
use Talaria\Context\RuntimeContext;
use Talaria\Exception\TransportException;
use Talaria\Flags\Flags;
use Talaria\Integration\ErrorIntegration;
use Talaria\Monitor\MonitorCheckIn;
use Talaria\Integration\UncaughtExceptionDump;
use Talaria\Protocol\ExceptionPayloadBuilder;
use Talaria\Tracing\BreadcrumbBuffer;
use Talaria\Tracing\ModelCallContext;
use Talaria\Tracing\NullSpanTransport;
use Talaria\Tracing\Span;
use Talaria\Tracing\SpanKind;
use Talaria\Tracing\SpanStatus;
use Talaria\Tracing\SqlSanitizer;
use Talaria\Tracing\SpanQueue;
use Talaria\Tracing\SpanTransport;
use Talaria\Tracing\SpanTransportInterface;
use Talaria\Tracing\TraceContext;
use Talaria\Tracing\Tracer;
use Talaria\Transport\EventQueue;
use Talaria\Transport\IngestBlockGate;
use Talaria\Transport\NullTransport;
use Talaria\Transport\ServerpodHttpTransport;
use Talaria\Transport\TransportInterface;

/**
 * Talaria capture client — enqueues events for batch ingest.
 *
 * Fail safe: construction never throws. A missing or invalid key, or a bad
 * init option, builds a disabled client whose methods do nothing and send
 * nothing. One warning is logged per process (`onWarning` option, else error_log).
 */
final class TalariaClient
{
    private readonly Config $config;
    private readonly EventQueue $queue;
    private readonly SpanQueue $spanQueue;
    private readonly AnalyticsQueue $analyticsQueue;
    private readonly Tracer $tracer;
    private readonly BreadcrumbBuffer $breadcrumbs;
    private readonly Identity $identity;
    public readonly Analytics $analytics;
    public readonly Flags $flags;
    private bool $closed = false;
    private bool $eventsDisabled = false;
    private bool $spansDisabled = false;
    private bool $analyticsDisabled = false;
    private bool $loggedIngestDisable = false;
    private readonly IngestBlockGate $blockGate;
    private ?ErrorIntegration $errorIntegration = null;
    private ?ServerpodHttpTransport $httpTransport = null;

    /**
     * Throwables already enqueued this request. Identity, not message text.
     *
     * @var \SplObjectStorage<\Throwable, null>
     */
    private \SplObjectStorage $capturedThrowables;

    /** Engine "Uncaught … thrown" dump already sent or suppressed this request. */
    private bool $engineFatalReported = false;

    /** Mutable default/root floor; initialized from config. */
    private SeverityLevel $minLevel;

    /** When true, scoped loggers cannot go below {@see $minLevel}. */
    private bool $enforceDefaultLevel;

    /**
     * Named logger presets from init.
     *
     * @var array<string, array{minLevel?: string|SeverityLevel, tags?: array<string, string>}>
     */
    private array $loggers;

    /** @var (callable(array<string, mixed>, array<string, mixed>): (?array<string, mixed>))|null */
    private $beforeSend;

    /** @var array<string, string> */
    private array $globalTags = [];

    /** @var array<string, mixed> */
    private array $globalExtra = [];

    /**
     * Capture processors for per-request enrichment (tags/extra).
     *
     * @var list<callable(array{tags: array<string, string>, extra: array<string, mixed>}): array{tags?: array<string, string>, extra?: array<string, mixed>}>
     */
    private array $processors = [];

    /**
     * Options take `onWarning` (callable(string): void) to route the one
     * "Talaria is disabled" warning to a framework logger.
     *
     * @param array<string, mixed>|Config $options
     */
    public function __construct(
        array|Config $options,
        ?TransportInterface $transport = null,
        ?EventQueue $queue = null,
        ?callable $clock = null,
        ?SpanTransportInterface $spanTransport = null,
        ?SpanQueue $spanQueue = null,
        ?AnalyticsTransportInterface $analyticsTransport = null,
        ?AnalyticsQueue $analyticsQueue = null,
    ) {
        $this->config = self::buildConfig($options);
        $this->blockGate = new IngestBlockGate();
        $enabled = $this->config->enabled;
        if (!$enabled) {
            $onWarning = is_array($options) && is_callable($options['onWarning'] ?? null)
                ? $options['onWarning']
                : null;
            FailSafe::warnDisabledOnce(
                $this->config->disabledReason ?? '[Talaria] Talaria is disabled.',
                $onWarning,
            );
            // Nothing is sent, whatever was injected.
            $transport = new NullTransport();
            $spanTransport = new NullSpanTransport();
            $analyticsTransport = new NullAnalyticsTransport();
            $queue = null;
            $spanQueue = null;
            $analyticsQueue = null;
        }
        $this->identity = new Identity(
            userId: $this->config->userId,
            anonymousId: $this->config->anonymousId,
            sessionId: $this->config->sessionId ?? '',
        );
        $this->globalTags = $this->config->tags;
        $this->minLevel = $this->config->minLevel;
        $this->enforceDefaultLevel = $this->config->enforceDefaultLevel;
        $this->loggers = $this->config->loggers;
        $this->beforeSend = $this->config->beforeSend;
        $this->breadcrumbs = new BreadcrumbBuffer();
        $this->capturedThrowables = new \SplObjectStorage();

        $transport ??= new ServerpodHttpTransport(
            $this->config->url,
            $this->config->apiKey,
            $this->config->httpTimeoutSeconds,
        );
        if ($transport instanceof ServerpodHttpTransport) {
            $this->httpTransport = $transport;
        }

        if ($spanTransport === null) {
            $spanTransport = $transport instanceof NullTransport
                ? new NullSpanTransport()
                : new SpanTransport(
                    $this->config->url,
                    $this->config->apiKey,
                    $this->config->httpTimeoutSeconds,
                );
        }

        $isPaused = fn (): bool => $this->blockGate->isBlocked();
        /** @var (callable(TransportException): void)|null $spanErrorHandler */
        $spanErrorHandler = null;
        $onSpanError = static function (TransportException $e) use (&$spanErrorHandler): void {
            if ($spanErrorHandler !== null) {
                $spanErrorHandler($e);
            }
        };
        $this->spanQueue = $spanQueue ?? new SpanQueue(
            $spanTransport,
            $this->config->maxBatchSize,
            $this->config->flushIntervalMs,
            $clock,
            $onSpanError,
            $isPaused,
        );
        $this->tracer = new Tracer($this->config, $this->spanQueue, $this->identity);
        $spanErrorHandler = function (TransportException $e): void {
            $this->handleTransportError($e, 'spans');
            FailSafe::logRateLimited('spans', $e->getMessage());
        };

        $onError = function (TransportException $e): void {
            $this->handleTransportError($e, 'events');
            FailSafe::logRateLimited('events', $e->getMessage());
        };
        $onAnalyticsError = function (TransportException $e): void {
            $this->handleTransportError($e, 'analytics');
            FailSafe::logRateLimited('analytics', $e->getMessage());
        };

        if ($analyticsTransport === null) {
            $analyticsTransport = $transport instanceof NullTransport
                ? new NullAnalyticsTransport()
                : new AnalyticsTransport(
                    $this->config->url,
                    $this->config->apiKey,
                    $this->config->httpTimeoutSeconds,
                );
        }

        $this->queue = $queue ?? new EventQueue(
            $transport,
            $this->config->maxBatchSize,
            $this->config->flushIntervalMs,
            $clock,
            $onError,
            $isPaused,
        );

        $this->analyticsQueue = $analyticsQueue ?? new AnalyticsQueue(
            $analyticsTransport,
            $this->config->maxBatchSize,
            $this->config->flushIntervalMs,
            $clock,
            $onAnalyticsError,
            $isPaused,
        );

        $this->analytics = new Analytics(
            $this->config,
            $this->identity,
            $this->analyticsQueue,
            $this->tracer,
            fn (): bool => $this->closed || $this->analyticsDisabled || !$this->config->enableAnalytics,
        );
        $this->flags = new Flags(
            $this->config,
            $this->identity,
            fn (): ?\Talaria\Flags\FlagsHttpClient => $this->httpTransport,
        );

        if (!$enabled) {
            $this->eventsDisabled = true;
            $this->analyticsDisabled = true;
            $this->disableSpans();

            return;
        }

        if ($this->config->defaultIntegrations) {
            $this->errorIntegration = new ErrorIntegration($this);
            $this->errorIntegration->register();
        }

        $remoteConfig = !is_array($options) || ($options['remoteConfig'] ?? true) !== false;
        if ($remoteConfig && $transport instanceof ServerpodHttpTransport) {
            $this->bootstrapPolicy($transport);
        }
        if ($this->config->enableFlags) {
            $this->flags->maybeRefresh();
        }
    }

    /**
     * @param array<string, mixed>|Config $options
     */
    private static function buildConfig(array|Config $options): Config
    {
        if ($options instanceof Config) {
            return $options;
        }
        try {
            return new Config($options);
        } catch (\Throwable $e) {
            return new Config([], '[Talaria] Init options are invalid: ' . $e->getMessage() . ' Talaria is disabled.');
        }
    }

    /**
     * False when the key is missing or invalid, or an init option is bad.
     */
    public function isEnabled(): bool
    {
        return $this->config->enabled;
    }

    private function bootstrapPolicy(ServerpodHttpTransport $transport): void
    {
        $key = 'talaria.sdkConfig.' . substr(hash('sha256', $this->config->apiKey), 0, 16);
        $cached = null;
        if (function_exists('apcu_fetch')) {
            $hit = apcu_fetch($key, $ok);
            $cached = $ok && is_array($hit) ? $hit : null;
        }
        if (is_array($cached) && isset($cached['fetchedAt'], $cached['document']) && is_array($cached['document'])) {
            $ttl = (int) ($cached['document']['ttlSeconds'] ?? 300);
            $ttl = max(60, min(3600, $ttl));
            if ((time() - (int) $cached['fetchedAt']) < $ttl) {
                $this->config->applySdkDocument($cached['document']);
                $this->blockGate->applyFromDocument($cached['document']['ingestBlock'] ?? null);
                $this->flags->setPollIntervalSeconds($ttl);

                return;
            }
            $this->config->applySdkDocument($cached['document']);
            $this->blockGate->applyFromDocument($cached['document']['ingestBlock'] ?? null);
            $this->flags->setPollIntervalSeconds($ttl);
        }
        try {
            $revision = is_array($cached) && is_array($cached['document'] ?? null)
                ? ($cached['document']['revision'] ?? null)
                : null;
            $query = [
                'schemaVersion' => 1,
                'sdkName' => 'talaria-php',
                'platform' => 'php',
            ];
            if (is_string($revision) && $revision !== '') {
                $query['revision'] = $revision;
            }
            $document = $transport->getJson('v1/sdk-config?' . http_build_query($query), 0.2);
            if (($document['unchanged'] ?? false) !== true) {
                $this->config->applySdkDocument($document);
                $this->blockGate->applyFromDocument($document['ingestBlock'] ?? null);
                $stored = $document;
            } else {
                $stored = is_array($cached['document'] ?? null) ? $cached['document'] : null;
                if (is_array($stored)) {
                    $this->blockGate->applyFromDocument($stored['ingestBlock'] ?? null);
                }
            }
            if (is_array($stored)) {
                $ttl = max(60, min(3600, (int) ($stored['ttlSeconds'] ?? 300)));
                $this->flags->setPollIntervalSeconds($ttl);
                if (function_exists('apcu_store')) {
                    apcu_store($key, ['fetchedAt' => time(), 'document' => $stored], 3600);
                }
            }
        } catch (\Throwable) {
            // Errors keep flowing. The next request tries again.
        }
    }

    public function getConfig(): Config
    {
        return $this->config;
    }

    public function getMinLevel(): SeverityLevel
    {
        return $this->minLevel;
    }

    public function setMinLevel(string|SeverityLevel $level): void
    {
        $this->minLevel = SeverityLevel::tryFromMixed($level) ?? $this->minLevel;
    }

    public function isEnforceDefaultLevel(): bool
    {
        return $this->enforceDefaultLevel;
    }

    public function setEnforceDefaultLevel(bool $enforce): void
    {
        $this->enforceDefaultLevel = $enforce;
    }

    public function isLevelEnabled(string|SeverityLevel $level): bool
    {
        $severity = SeverityLevel::tryFromMixed($level) ?? SeverityLevel::Info;

        return $severity->atLeast($this->minLevel);
    }

    /**
     * Create a scoped logger. Pass a preset name string, or options
     * (`tags`, `minLevel`, optional `name` to merge a named preset).
     *
     * @param string|array{name?: string, tags?: array<string, string>, minLevel?: string|SeverityLevel} $options
     */
    public function logger(string|array $options = []): Logger
    {
        return new Logger($this, $this->resolveLoggerOptions($options));
    }

    /**
     * @param string|array{name?: string, tags?: array<string, string>, minLevel?: string|SeverityLevel} $options
     * @return array{tags?: array<string, string>, minLevel?: string|SeverityLevel|null}
     */
    public function resolveLoggerOptions(string|array $options = []): array
    {
        if (is_string($options)) {
            $preset = $this->loggers[$options] ?? [];

            return [
                'tags' => $preset['tags'] ?? [],
                'minLevel' => $preset['minLevel'] ?? null,
            ];
        }

        $name = isset($options['name']) && is_string($options['name']) ? $options['name'] : null;
        $preset = $name !== null ? ($this->loggers[$name] ?? []) : [];

        $tags = array_merge(
            Config::normalizeTags(is_array($preset['tags'] ?? null) ? $preset['tags'] : []),
            Config::normalizeTags(is_array($options['tags'] ?? null) ? $options['tags'] : []),
        );

        $minLevel = array_key_exists('minLevel', $options)
            ? $options['minLevel']
            : ($preset['minLevel'] ?? null);

        $resolved = ['tags' => $tags];
        if ($minLevel !== null) {
            $resolved['minLevel'] = $minLevel;
        }

        return $resolved;
    }

    /**
     * @param array<string, string> $tags
     */
    public function withTags(array $tags): Logger
    {
        return $this->logger(['tags' => $tags]);
    }

    public function debug(string $message, array $context = []): void
    {
        $this->captureMessage($message, SeverityLevel::Debug, $context);
    }

    public function info(string $message, array $context = []): void
    {
        $this->captureMessage($message, SeverityLevel::Info, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        $this->captureMessage($message, SeverityLevel::Warning, $context);
    }

    /** Alias of {@see warning()} — wire level stays `warning`. */
    public function warn(string $message, array $context = []): void
    {
        $this->captureMessage($message, SeverityLevel::Warning, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->captureMessage($message, SeverityLevel::Error, $context);
    }

    public function fatal(string $message, array $context = []): void
    {
        $this->captureMessage($message, SeverityLevel::Fatal, $context);
    }

    public function log(string|SeverityLevel $level, string $message, array $context = []): void
    {
        $this->captureMessage($message, $level, $context);
    }

    /**
     * @param array{
     *   tags?: array<string, mixed>,
     *   extra?: array<string, mixed>,
     *   userId?: string|null,
     *   anonymousId?: string|null,
     *   title?: string|null,
     *   mechanism?: array{type?: string, handled?: bool, synthetic?: bool},
     * } $context
     */
    public function captureException(\Throwable $exception, array $context = []): void
    {
        $this->captureExceptionInternal($exception, $context, respectMinLevel: true);
    }

    /**
     * Logger-originated exception capture. Applies client {@see $minLevel} only when
     * {@see $enforceDefaultLevel} is true (scoped logger already gated on effective level).
     *
     * @param array{
     *   tags?: array<string, mixed>,
     *   extra?: array<string, mixed>,
     *   userId?: string|null,
     *   anonymousId?: string|null,
     *   title?: string|null,
     *   mechanism?: array{type?: string, handled?: bool, synthetic?: bool},
     * } $context
     *
     * @internal
     */
    public function captureExceptionFromLogger(\Throwable $exception, array $context = []): void
    {
        $this->captureExceptionInternal(
            $exception,
            $context,
            respectMinLevel: $this->enforceDefaultLevel,
        );
    }

    /**
     * @param array{
     *   tags?: array<string, mixed>,
     *   extra?: array<string, mixed>,
     *   userId?: string|null,
     *   anonymousId?: string|null,
     *   title?: string|null,
     * } $context
     */
    public function captureMessage(
        string $message,
        string|SeverityLevel $level = SeverityLevel::Info,
        array $context = [],
    ): void {
        $this->captureMessageInternal($message, $level, $context, respectMinLevel: true);
    }

    /**
     * Logger-originated message capture. Applies client {@see $minLevel} only when
     * {@see $enforceDefaultLevel} is true (scoped logger already gated on effective level).
     *
     * @param array{
     *   tags?: array<string, mixed>,
     *   extra?: array<string, mixed>,
     *   userId?: string|null,
     *   anonymousId?: string|null,
     *   title?: string|null,
     * } $context
     *
     * @internal
     */
    public function captureMessageFromLogger(
        string $message,
        string|SeverityLevel $level = SeverityLevel::Info,
        array $context = [],
    ): void {
        $this->captureMessageInternal(
            $message,
            $level,
            $context,
            respectMinLevel: $this->enforceDefaultLevel,
        );
    }

    /**
     * @param array{
     *   tags?: array<string, mixed>,
     *   extra?: array<string, mixed>,
     *   userId?: string|null,
     *   anonymousId?: string|null,
     *   title?: string|null,
     *   mechanism?: array{type?: string, handled?: bool, synthetic?: bool},
     * } $context
     */
    private function captureExceptionInternal(
        \Throwable $exception,
        array $context,
        bool $respectMinLevel,
    ): void {
        if ($this->closed || $this->eventsDisabled) {
            return;
        }
        try {
            $this->captureExceptionUnsafe($exception, $context, $respectMinLevel);
        } catch (\Throwable $e) {
            FailSafe::logRateLimited('capture', 'captureException failed: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function captureExceptionUnsafe(
        \Throwable $exception,
        array $context,
        bool $respectMinLevel,
    ): void {
        if ($respectMinLevel && !SeverityLevel::Error->atLeast($this->minLevel)) {
            return;
        }
        if (EventFilters::shouldDrop(
            $exception->getMessage() !== '' ? $exception->getMessage() : $exception::class,
            $exception->getTraceAsString(),
            $this->config->ignoreErrors,
            $this->config->ignoreUrls,
        )) {
            return;
        }
        if ($this->capturedThrowables->contains($exception)) {
            return;
        }
        if (
            UncaughtExceptionDump::isEngineFatal($exception->getMessage())
            && ($this->capturedThrowables->count() > 0 || $this->engineFatalReported)
        ) {
            return;
        }

        $this->tracer->markError($exception->getMessage());

        if (!$this->config->shouldSample()) {
            return;
        }

        $mechanism = is_array($context['mechanism'] ?? null) ? $context['mechanism'] : null;
        $exceptionPayload = ExceptionPayloadBuilder::fromThrowable($exception, $mechanism);

        $extra = array_merge(
            $this->globalExtra,
            is_array($context['extra'] ?? null) ? $context['extra'] : [],
        );
        $stamp = ModelCallContext::read($exception);
        if ($stamp !== null) {
            $tags = is_array($context['tags'] ?? null) ? $context['tags'] : [];
            if (isset($stamp['model']) && is_string($stamp['model']) && $stamp['model'] !== '') {
                $tags['gen_ai.request.model'] = $stamp['model'];
            }
            $tags['gen_ai.operation.name'] = $stamp['operation'];
            $tags['gen_ai.provider.name'] = $stamp['provider'];
            $context['tags'] = $tags;
            if (isset($stamp['statusCode'])) {
                $extra['status_code'] = $stamp['statusCode'];
            }
        }

        $defaultTitle = ExceptionPayloadBuilder::shortName($exception);

        $enqueued = $this->enqueueBuilt(
            message: $exception->getMessage() !== '' ? $exception->getMessage() : $exception::class,
            level: SeverityLevel::Error,
            title: is_string($context['title'] ?? null) ? $context['title'] : $defaultTitle,
            stackTrace: $exception->getTraceAsString(),
            context: [
                'tags' => $context['tags'] ?? null,
                'extra' => $extra,
                'userId' => $context['userId'] ?? null,
                'anonymousId' => $context['anonymousId'] ?? null,
            ],
            exception: $exceptionPayload,
            platform: 'php',
            originalContext: $context,
        );
        if ($enqueued) {
            $this->capturedThrowables->attach($exception);
        }
    }

    /**
     * Fatal from the shutdown handler. Skips PHP's "Uncaught … thrown" echo
     * when this request already captured the throwable (or that dump).
     */
    public function captureUnhandledError(string $message, int $severity, string $file, int $line): void
    {
        $engineFatal = UncaughtExceptionDump::isEngineFatal($message);
        if ($engineFatal && ($this->hasCapturedException() || $this->engineFatalReported)) {
            return;
        }

        $capturedBefore = $this->capturedThrowables->count();
        $this->captureException(new \ErrorException($message, 0, $severity, $file, $line), [
            'mechanism' => [
                'type' => 'generic',
                'handled' => false,
                'synthetic' => false,
            ],
        ]);

        if ($engineFatal && $this->capturedThrowables->count() > $capturedBefore) {
            $this->engineFatalReported = true;
        }
    }

    public function hasCapturedException(): bool
    {
        return $this->capturedThrowables->count() > 0;
    }

    /**
     * @param array{
     *   tags?: array<string, mixed>,
     *   extra?: array<string, mixed>,
     *   userId?: string|null,
     *   anonymousId?: string|null,
     *   title?: string|null,
     * } $context
     */
    private function captureMessageInternal(
        string $message,
        string|SeverityLevel $level,
        array $context,
        bool $respectMinLevel,
    ): void {
        if ($this->closed || $this->eventsDisabled) {
            return;
        }
        try {
            $this->captureMessageUnsafe($message, $level, $context, $respectMinLevel);
        } catch (\Throwable $e) {
            FailSafe::logRateLimited('capture', 'captureMessage failed: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function captureMessageUnsafe(
        string $message,
        string|SeverityLevel $level,
        array $context,
        bool $respectMinLevel,
    ): void {

        $severity = SeverityLevel::tryFromMixed($level) ?? SeverityLevel::Info;
        if ($respectMinLevel && !$severity->atLeast($this->minLevel)) {
            return;
        }
        if (EventFilters::shouldDrop(
            $message,
            null,
            $this->config->ignoreErrors,
            $this->config->ignoreUrls,
        )) {
            return;
        }
        if (
            UncaughtExceptionDump::isEngineFatal($message)
            && ($this->hasCapturedException() || $this->engineFatalReported)
        ) {
            return;
        }
        if ($severity->atLeast(SeverityLevel::Error)) {
            $this->tracer->markError($message);
        }
        if (!$this->config->shouldSample()) {
            return;
        }

        $extra = array_merge(
            $this->globalExtra,
            is_array($context['extra'] ?? null) ? $context['extra'] : [],
        );

        $enqueued = $this->enqueueBuilt(
            message: $message,
            level: $severity,
            title: is_string($context['title'] ?? null) ? $context['title'] : null,
            stackTrace: null,
            context: [
                'tags' => $context['tags'] ?? null,
                'extra' => $extra,
                'userId' => $context['userId'] ?? null,
                'anonymousId' => $context['anonymousId'] ?? null,
            ],
            platform: 'php',
            originalContext: $context,
        );
        if ($enqueued && UncaughtExceptionDump::isEngineFatal($message)) {
            $this->engineFatalReported = true;
        }
    }

    /**
     * @param array{
     *   timestamp?: string,
     *   type?: string,
     *   category?: string|null,
     *   message?: string|null,
     *   level?: string|null,
     *   data?: array<string, mixed>
     * } $breadcrumb
     */
    public function addBreadcrumb(array $breadcrumb): void
    {
        $this->breadcrumbs->add($breadcrumb);
    }

    public function clearBreadcrumbs(): void
    {
        $this->breadcrumbs->clear();
    }

    /**
     * @param array<string, string> $attributes
     */
    public function startTransaction(
        string $name,
        string|SpanKind $kind = SpanKind::Server,
        array $attributes = [],
    ): Span {
        return $this->tracer->startTransaction($name, $kind, $attributes);
    }

    /**
     * @param array<string, string> $attributes
     */
    public function startSpan(
        string $name,
        string|SpanKind $kind = SpanKind::Internal,
        array $attributes = [],
    ): Span {
        return $this->tracer->startSpan($name, $kind, $attributes);
    }

    public function recordsQuerySpans(): bool
    {
        return $this->tracer->recordsQuerySpans();
    }

    /**
     * Turn automatic SQL spans off until the transaction ends or this is set true.
     */
    public function setRecordQuerySpans(bool $record): void
    {
        $this->tracer->setRecordQuerySpans($record);
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function withoutQuerySpans(callable $fn): mixed
    {
        return $this->tracer->withoutQuerySpans($fn);
    }

    /**
     * Time $run and record one CLIENT span, rolling it into an identical query
     * already recorded under the current parent.
     *
     * @template T
     * @param callable(): T $run
     * @return T
     */
    public function recordQuery(string $sql, string $system, callable $run): mixed
    {
        if (!$this->tracer->isEnabled() || !$this->tracer->recordsQuerySpans()) {
            try {
                return $run();
            } catch (\Throwable $e) {
                $this->addQueryBreadcrumb($system, SqlSanitizer::operation($sql));
                throw $e;
            }
        }

        $span = $this->startSpan(
            SqlSanitizer::spanName($sql),
            SpanKind::Client,
            SqlSanitizer::attributes($sql, $system),
        );
        try {
            $result = $run();
            $span->setStatus(SpanStatus::Ok);
            $this->addQueryBreadcrumb($system, SqlSanitizer::operation($sql));

            return $result;
        } catch (\Throwable $e) {
            $span->setStatus(SpanStatus::Error, $e->getMessage());
            $this->tracer->markError($e->getMessage());
            $this->addQueryBreadcrumb($system, SqlSanitizer::operation($sql));
            throw $e;
        } finally {
            $span->end();
        }
    }

    /**
     * Record a query that has already finished (Laravel QueryExecuted).
     *
     * @param array<string, string> $attributes
     */
    public function recordFinishedQuery(
        string $sql,
        string $system,
        float $durationMs,
        bool $failed = false,
        ?string $error = null,
        array $attributes = [],
    ): void {
        $this->addQueryBreadcrumb($system, SqlSanitizer::operation($sql));
        if (!$this->tracer->isEnabled() || !$this->tracer->recordsQuerySpans()) {
            return;
        }

        $endMs = (int) floor(microtime(true) * 1000);
        $startMs = $endMs - (int) round(max(0, $durationMs));
        $span = $this->startSpan(
            SqlSanitizer::spanName($sql),
            SpanKind::Client,
            array_merge(SqlSanitizer::attributes($sql, $system), $attributes),
        );
        $span->reviseWindow(
            RuntimeContext::isoFromUnixMs($startMs),
            RuntimeContext::isoFromUnixMs($endMs),
        );
        if ($failed) {
            $span->setStatus(SpanStatus::Error, $error);
            $this->tracer->markError($error);
        } else {
            $span->setStatus(SpanStatus::Ok);
        }
        $span->end(RuntimeContext::isoFromUnixMs($endMs));
    }

    private function addQueryBreadcrumb(string $system, string $operation): void
    {
        $this->addBreadcrumb([
            'type' => 'query',
            'category' => 'db',
            'message' => $operation,
            'level' => 'info',
            'data' => ['db.system.name' => $system],
        ]);
    }

    public function getTracer(): Tracer
    {
        return $this->tracer;
    }

    /**
     * W3C `traceparent` for the active span, or null when tracing is off / idle.
     */
    public function getTraceparent(): ?string
    {
        $span = $this->tracer->currentSpan() ?? $this->tracer->rootSpan();
        if ($span === null) {
            return null;
        }
        if ($span->traceId === str_repeat('0', 32) || $span->spanId === str_repeat('0', 16)) {
            return null;
        }

        return TraceContext::format($span->traceId, $span->spanId, $this->tracer->isSampled());
    }

    /**
     * @param array<string, string> $tags
     */
    public function setTags(array $tags): void
    {
        $this->globalTags = array_merge($this->globalTags, Config::normalizeTags($tags));
    }

    /**
     * Register a capture-time processor for per-request tags/extra.
     *
     * Prefer this over {@see setTags()} for request-scoped dimensions when the
     * client is a long-lived singleton (e.g. Silverstripe Injector).
     *
     * @param callable(array{tags: array<string, string>, extra: array<string, mixed>}): array{tags?: array<string, string>, extra?: array<string, mixed>} $processor
     */
    public function addProcessor(callable $processor): void
    {
        $this->processors[] = $processor;
    }

    /**
     * @param array<string, mixed> $extra
     */
    public function setExtra(array $extra): void
    {
        $this->globalExtra = array_merge($this->globalExtra, $extra);
    }

    public function setUser(?string $userId): void
    {
        $this->identity->setUser($userId);
    }

    public function setAnonymousId(?string $anonymousId): void
    {
        $this->identity->setAnonymousId($anonymousId);
    }

    /**
     * Override the in-memory session id. Does not write cookies.
     */
    public function setSessionId(string $sessionId): void
    {
        $this->identity->setSessionId($sessionId);
    }

    public function getIdentity(): Identity
    {
        return $this->identity;
    }

    /**
     * Post a job check-in immediately. The event queue is not used.
     *
     * @param array{
     *   crontab?: string,
     *   timezone?: string,
     *   intervalSeconds?: int,
     *   marginSeconds?: int,
     *   maxRuntimeSeconds?: int,
     *   durationSeconds?: float,
     *   logTail?: string,
     *   resource?: array<string, string>
     * } $schedule
     * @return array<string, mixed>
     */
    public function checkIn(string $slug, string $status, array $schedule = []): array
    {
        if ($this->httpTransport === null) {
            return [];
        }
        try {
            return $this->httpTransport->postJson(
                "v1/monitors/{$slug}/check-ins",
                MonitorCheckIn::payload($slug, $status, $schedule),
                max(2.0, $this->config->httpTimeoutSeconds),
            );
        } catch (\Throwable $e) {
            FailSafe::logRateLimited('monitors', 'check-in failed: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * POST /v1/client-reports. The body is plain JSON with no input wrapper.
     *
     * @param array<string, mixed> $report
     */
    public function reportClient(array $report): void
    {
        if ($this->httpTransport === null) {
            return;
        }
        try {
            $this->httpTransport->postClientReport(
                $report,
                max(2.0, $this->config->httpTimeoutSeconds),
            );
        } catch (\Throwable $e) {
            FailSafe::logRateLimited('client-reports', 'client report failed: ' . $e->getMessage());
        }
    }

    /**
     * Clear per-request state on long-lived workers (Octane, Horizon, queue).
     *
     * Does not re-enable a process-level ingest kill switch, and does not
     * change init options (url, sample rates, default tags).
     */
    public function resetRequestState(): void
    {
        $this->breadcrumbs->clear();
        $this->capturedThrowables = new \SplObjectStorage();
        $this->engineFatalReported = false;
        $this->processors = [];
        $this->globalTags = $this->config->tags;
        $this->globalExtra = [];
        $this->identity->restore(
            $this->config->userId,
            $this->config->anonymousId,
            $this->config->sessionId,
        );
        $this->tracer->reset();
        $this->flags->resetRequestState();
        if ($this->config->enableFlags) {
            $this->flags->maybeRefresh();
        }
    }

    public function flush(): void
    {
        // Only finish the FCGI request when the HTTP response is already underway
        // (e.g. shutdown after output). Calling this mid-action before headers/body
        // are sent would close an empty response and drop the real reply.
        try {
            if (function_exists('fastcgi_finish_request') && headers_sent()) {
                @fastcgi_finish_request();
            }
            $this->queue->flush();
            $this->spanQueue->flush();
            $this->analyticsQueue->flush();
        } catch (\Throwable $e) {
            FailSafe::logRateLimited('flush', 'flush failed: ' . $e->getMessage());
        }
    }

    public function close(): void
    {
        $this->flush();
        $this->closed = true;
        $this->errorIntegration?->unregister();
    }

    public function queueSize(): int
    {
        return $this->queue->count();
    }

    public function spanQueueSize(): int
    {
        return $this->spanQueue->count();
    }

    public function analyticsQueueSize(): int
    {
        return $this->analyticsQueue->count();
    }

    public function isEventsIngestDisabled(): bool
    {
        return $this->eventsDisabled;
    }

    public function isSpansIngestDisabled(): bool
    {
        return $this->spansDisabled;
    }

    public function isAnalyticsIngestDisabled(): bool
    {
        return $this->analyticsDisabled;
    }

    public function isIngestBlocked(): bool
    {
        return $this->blockGate->isBlocked();
    }

    /**
     * @param 'events'|'spans'|'analytics' $signal
     */
    private function handleTransportError(TransportException $error, string $signal): void
    {
        if ($this->blockGate->applyFromError($error->ingestError())) {
            return;
        }
        if (!$error->isPermanent()) {
            return;
        }
        $parsed = $error->ingestError();
        $signalOff = $parsed?->disabledSignal();
        if ($signalOff === 'spans') {
            $this->disableSpans();
            return;
        }
        if ($signalOff === 'analytics') {
            $this->analyticsDisabled = true;
            return;
        }
        if ($signalOff === 'events') {
            $this->eventsDisabled = true;
            return;
        }
        if ($error->isScopeOnly()) {
            match ($signal) {
                'spans' => $this->disableSpans(),
                'analytics' => $this->analyticsDisabled = true,
                default => $this->eventsDisabled = true,
            };
        } else {
            $this->eventsDisabled = true;
            $this->analyticsDisabled = true;
            $this->disableSpans();
        }
        if (!$this->loggedIngestDisable) {
            $this->loggedIngestDisable = true;
            error_log('[Talaria] ingest disabled after permanent client error: ' . $error->getMessage());
        }
    }

    private function disableSpans(): void
    {
        $this->spansDisabled = true;
        if (isset($this->tracer)) {
            $this->tracer->disableIngest();
        }
    }

    /**
     * @param array{
     *   tags?: array<string, mixed>|null,
     *   extra?: array<string, mixed>|null,
     *   userId?: string|null,
     *   anonymousId?: string|null,
     * } $context
     * @param array<string, mixed>|null $exception
     * @param array<string, mixed>|null $originalContext
     */
    private function enqueueBuilt(
        string $message,
        SeverityLevel $level,
        ?string $title,
        ?string $stackTrace,
        array $context,
        ?array $exception = null,
        ?string $platform = null,
        ?array $originalContext = null,
    ): bool {
        if ($this->eventsDisabled) {
            return false;
        }
        $runtime = RuntimeContext::collect();

        // Later wins: automatic → global → processors → per-call (scope tags already in context).
        $tags = array_merge(
            Config::normalizeTags($runtime['tags']),
            $this->globalTags,
        );
        $extra = array_merge(
            $runtime['extra'],
            is_array($context['extra'] ?? null) ? $context['extra'] : [],
        );

        $bag = ['tags' => $tags, 'extra' => $extra];
        foreach ($this->processors as $processor) {
            $result = $processor($bag);
            if (!is_array($result)) {
                continue;
            }
            if (isset($result['tags']) && is_array($result['tags'])) {
                $bag['tags'] = array_merge($bag['tags'], Config::normalizeTags($result['tags']));
            }
            if (isset($result['extra']) && is_array($result['extra'])) {
                $bag['extra'] = array_merge($bag['extra'], $result['extra']);
            }
        }

        $tags = array_merge(
            $bag['tags'],
            Config::normalizeTags(is_array($context['tags'] ?? null) ? $context['tags'] : []),
            $this->flags->stampTags(),
        );
        $extra = $bag['extra'];

        $userId = null;
        if (is_string($context['userId'] ?? null) && $context['userId'] !== '') {
            $userId = $context['userId'];
        } elseif ($this->identity->userId !== null) {
            $userId = $this->identity->userId;
        }

        $anonymousId = null;
        if (is_string($context['anonymousId'] ?? null) && $context['anonymousId'] !== '') {
            $anonymousId = $context['anonymousId'];
        } elseif ($this->identity->anonymousId !== null) {
            $anonymousId = $this->identity->anonymousId;
        }

        if ($this->beforeSend !== null) {
            $eventBag = [
                'message' => $message,
                'level' => $level->value,
                'eventType' => $level->toEventType(),
                'title' => $title,
                'tags' => $tags,
                'extra' => $extra,
                'userId' => $userId,
                'anonymousId' => $anonymousId,
                'exception' => $exception,
            ];
            $hint = [
                'originalContext' => $originalContext,
                'isException' => $exception !== null,
            ];
            try {
                $result = ($this->beforeSend)($eventBag, $hint);
            } catch (\Throwable $e) {
                error_log('[Talaria] beforeSend failed: ' . $e->getMessage());

                return false;
            }
            if ($result === null) {
                return false;
            }
            if (!is_array($result)) {
                return false;
            }
            $message = is_string($result['message'] ?? null) ? $result['message'] : $message;
            if (isset($result['level'])) {
                $level = SeverityLevel::tryFromMixed(
                    $result['level'] instanceof SeverityLevel
                        ? $result['level']
                        : (string) $result['level'],
                ) ?? $level;
            }
            $title = array_key_exists('title', $result)
                ? (is_string($result['title']) ? $result['title'] : null)
                : $title;
            $tags = isset($result['tags']) && is_array($result['tags'])
                ? Config::normalizeTags($result['tags'])
                : $tags;
            $extra = isset($result['extra']) && is_array($result['extra'])
                ? $result['extra']
                : $extra;
            $userId = array_key_exists('userId', $result)
                ? (is_string($result['userId']) && $result['userId'] !== '' ? $result['userId'] : null)
                : $userId;
            $anonymousId = array_key_exists('anonymousId', $result)
                ? (is_string($result['anonymousId']) && $result['anonymousId'] !== '' ? $result['anonymousId'] : null)
                : $anonymousId;
            $exception = array_key_exists('exception', $result)
                ? (is_array($result['exception']) ? $result['exception'] : null)
                : $exception;
        }

        $extraJson = null;
        if ($extra !== []) {
            try {
                $extraJson = json_encode($extra, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            } catch (\JsonException) {
                $extraJson = null;
            }
        }

        $active = $this->tracer->currentSpan() ?? $this->tracer->rootSpan();
        $traceId = $active !== null && ($active->isRecording() || $active->hasEnded()) && $active->traceId !== str_repeat('0', 32)
            ? $active->traceId
            : null;
        $spanId = $active !== null && ($active->isRecording() || $active->hasEnded()) && $active->spanId !== str_repeat('0', 16)
            ? $active->spanId
            : null;
        if ($traceId !== null) {
            $this->tracer->retain();
        }

        $isError = $level->atLeast(SeverityLevel::Error);
        $breadcrumbs = $isError ? $this->breadcrumbs->snapshot() : null;
        if ($breadcrumbs === []) {
            $breadcrumbs = null;
        }

        $event = new Event(
            message: $message,
            level: $level,
            eventType: $level->toEventType(),
            title: $title,
            stackTrace: $stackTrace,
            release: $this->config->release,
            commitSha: $this->config->commitSha,
            releaseRefKind: $this->config->releaseRefKind,
            userId: $userId,
            sessionId: $this->identity->sessionId,
            requestId: $runtime['requestId'],
            url: $runtime['url'],
            tags: $tags !== [] ? $tags : null,
            extraJson: $extraJson,
            timestamp: RuntimeContext::isoTimestamp(),
            exception: $exception,
            platform: $platform,
            traceId: $traceId,
            spanId: $spanId,
            breadcrumbs: $breadcrumbs,
            userAgent: isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT'])
                ? $_SERVER['HTTP_USER_AGENT']
                : null,
            anonymousId: $anonymousId,
        );

        $this->queue->enqueue($event);

        $this->breadcrumbs->add([
            'type' => $exception !== null ? 'error' : 'default',
            'category' => $exception !== null ? 'exception' : 'log',
            'message' => $message,
            'level' => $level->value,
        ]);

        return true;
    }
}
