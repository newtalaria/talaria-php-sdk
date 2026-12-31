# Changelog

## [Unreleased]

- Fixed: when ingest answers HTTP 200 but refuses some items of a batch (for example `Ingest queue is full` while the ingest queue is full), the refused items were treated as sent and lost. The event queue now reads `failedCount` and `failures[].index` and resends only the items refused for a temporary reason, inside the same flush, at most 2 times, after 300 ms then 600 ms plus up to 20% jitter (about 0.9 s extra at worst). Outside CLI the retries wait for shutdown, even after the page has started streaming; on PHP-FPM the response is finished first with `fastcgi_finish_request()`, and on SAPIs without it (built-in server, mod_php) the retries are sent without the backoff sleep so the visitor is not held. PHP is per request, so nothing is kept for a later request. Permanent refusals (invalid payload, quota, paused workspace) are dropped as before, a missing or malformed failure list keeps the old behaviour, and an error during a retry is reported to the error handler and never thrown. Spans and analytics events refused for a temporary reason are retried the same way.
- Changed: every event now carries a client `eventId` (32 hex characters), assigned once per enqueue and kept on retries. The same `Event` object queued twice is stored twice, and the server acknowledges a resend without storing or billing it twice.
- Added: optional `ResponseTransportInterface` (and span/analytics equivalents) so a custom transport can return the decoded 2xx body; transports without it keep the old behaviour.
- Added (K-1): every event and analytics event carries top-level `serviceName` (option, `TALARIA_SERVICE_NAME`, `OTEL_SERVICE_NAME`, then `php`) and `serviceVersion` (new option, `TALARIA_SERVICE_VERSION`, then the release), cleaned by `ServiceField::normalize` (trim, invalid characters to `-`, max 128); spans use the same values. `tags.service` is a plain tag and no longer names the service.
- Added: `scrubFields` option, extra key names for the default scrubber (`Scrubber::setExtraFields`).
- Added: default key-name scrubber (C30). Values under credential-like keys in tags, extra and breadcrumbs are sent as `[Filtered]`.
- Added: `serviceName` falls back to `TALARIA_SERVICE_NAME`, then `OTEL_SERVICE_NAME`.
- Added: `sdk-options.json` at the repo root (`php scripts/sdk-options.php --check`), the source for the docs configuration pages.
- Added: the `serviceName` option names `service.name` on span resources (before this: `tags.service`, else `php`).
- Added: every event carries `sdkVersion` (`Talaria\Sdk::VERSION`), stored as `events.sdk_version`.
- Fixed: phpstan config still excluded the removed `src/Client.php`; nullsafe calls on Guzzle responses removed.
- Removed (greenfield cleanup): the deprecated `Talaria\Client` alias (use `TalariaClient`), `enforceDefaultLevel` and its getter and setter, and automatic `ip` (REMOTE_ADDR) collection in the runtime context.
- Changed: `guzzlehttp/guzzle` now allows `^7.0 || ^8.0`; error responses are read through `BadResponseException` (Guzzle 8 removed `hasResponse()`).

## Unreleased

## 3.1.1 - 2026-12-10

- Fixed: `TalariaClient` builds its tracer and span queue before the span error handler that uses them, so a transport error while the client is starting can no longer read an unset tracer (PHPStan `property.uninitializedReadonly`). The dev dependency range for PHPUnit is `^10.5 || ^11.0`, so the suite runs on PHP 8.1.

## 3.1.0 - 2026-11-26

- Grouped query spans now cover the group's wall time. When repeats of the same SQL under one parent fold into one span, the span runs from the first execution's start to the last execution's end, the convention Sentry and Datadog use. Before, it showed only the slowest run, so trace viewers drew a tiny bar and left the other runs as unexplained gaps. New attributes: `db.query.slowest_ms`, `db.query.first_start` and `db.query.last_end` (ISO 8601 UTC). `db.query.count` and `db.query.duration_sum_ms` (summed SQL time) are unchanged.
- IB3 ingest control: `ingest_blocked` is not a permanent failure. The SDK backs off for `retryAfterSeconds` (clamped 15 minutes to 24 hours), logs one warning, and does not send in between. `GET /v1/sdk-config` `ingestBlock` can pause or resume earlier. `forbidden_origin` is a permanent in-process stop. Queues hold their buffers while paused. The host app is never blocked or crashed.
- New `IngestBlockGate`. `IngestError` and `TransportException` carry `reason` and `retryAfterSeconds`. `TalariaClient::isIngestBlocked()` reports the pause.


## 3.0.3 - 2026-11-03

- Release 3.0.3.

## 3.0.2 - 2026-11-03

- Fail safe: a missing, empty, malformed or wrong-checksum key, a `self` cell with no URL, or a bad init option no longer throws. The SDK builds a disabled client: every capture, log, span, analytics, flag, check-in and flush call does nothing and nothing is sent. One warning per process names the problem and shows at most the key's first 8 characters. Pass `onWarning` (callable) to send it to a framework logger, otherwise it goes to `error_log`. `TalariaClient::isEnabled()`, `Config::$enabled` and `Config::$disabledReason` report the state.
- Transport faults never reach the host app. Queues also catch non-transport errors (e.g. JSON encoding), `checkIn()` returns `[]` on failure, and `reportClient()`, `flush()`, `Flags::loadDefinitions()` and capture calls swallow and log. Transport error lines are rate-limited to one per signal per minute.
- `Talaria::` facade calls before `init()` go to a disabled client instead of throwing.

## 3.0.1 - 2026-10-30

- Docs only: the README and `docs/logging-levels.md` describe the current release with no upgrade or migration notes. No code changes.

## 3.0.0 - 2026-10-30

Major release for the Talaria Ingest Spec (TIS) hard cut. There are no fallbacks for the 2.x key, host, or route formats.

- Breaking: API keys are checksummed `tal_(pk|sk)_(prod|stg|test|dev)_<cell>_<43 base62><6 CRC32 base62>`. `tal_live_` keys are rejected, and a bad grammar or checksum throws at init. Servers use a secret `tal_sk_` key. A publishable `tal_pk_` key logs one warning: ingest and `POST /v1/flags/evaluate` work, but monitors, releases, and `GET /v1/flags` need a secret key.
- Breaking: the `dsn` and `baseUrl` init options and `TALARIA_DSN` are removed. The ingest host comes from the key's cell (`https://ingest-<cell>.newtalaria.com`). The `url` option or `TALARIA_URL` is the only override. A `self` cell needs a URL. `Config::$baseUrl` is now `Config::$url`.
- Breaking: requests send `Authorization: Bearer` instead of `X-API-Key`.
- Breaking: the /v1 routes replace the Serverpod RPC routes. Batches go to `POST /v1/events`, `/v1/spans`, and `/v1/analytics` as plain JSON with no `input` wrapper. Remote config is `GET /v1/sdk-config`. Flags use `GET /v1/flags` and `POST /v1/flags/evaluate`. Discard reports go to `POST /v1/client-reports`.
- Breaking: errors are parsed as `application/problem+json`. `IngestError` exposes `code` and `requestId`, and `TransportException` exposes `problemCode` and `requestId`, instead of `className`.
- Breaking: `Talaria::monitor` checks in with `POST /v1/monitors/{slug}/check-ins`. Monitor tokens are `tal_mon_<cell>_…`.
- `OTEL_SERVICE_NAME` and `OTEL_RESOURCE_ATTRIBUTES` are read into tags. Code and `TALARIA_*` values win over `OTEL_*`.

## 2.1.0 - 2026-10-09

- `Talaria::monitor` sends `in_progress`, runs the callback, then `ok` or `error`, and posts `monitors/checkIn`. The API key needs `monitors:write`.

## 2.0.0 - 2026-10-01

- Breaking: `environment` is no longer an init option and is not sent on events, spans, or analytics. The API key decides the environment.

## 1.2.4 - 2026-09-30

- Feature flags: `Talaria::flags()` with `boolVariation` / `stringVariation` / `jsonVariation`, `setContext`, in-process cache, TTL refresh, and `loadDefinitions` for local evaluation.
- Stamp `flag.*` tags on captured events. Respect `flags.enabled` from `sdk/getConfig`.
- Can run alongside LaunchDarkly; Talaria flags join the same session/error graph.

## 1.2.3 - 2026-09-29

- Identical SQL under one parent is one span with `db.query.count` and `db.query.duration_sum_ms`. The span stays the slowest execution. Queries of 200ms or more, and failed queries, stay their own spans.
- A transaction stores at most 200 spans and keeps 32 slots for non-SQL spans. The root records `dropped_span_count` when a span is dropped.
- `withoutQuerySpans` and `setRecordQuerySpans(false)` turn automatic SQL spans off for one run.
- Query breadcrumbs use at most 15 of the 50 breadcrumb slots, so application breadcrumbs stay when a job runs thousands of queries.

## 1.2.2 - 2026-09-29

- Report each uncaught exception once. A second capture of the same throwable is dropped, and PHP's "Uncaught … thrown" shutdown fatal is not sent again as a separate event.

## 1.2.1 - 2026-09-27

- Package docs point at the marketing guides.

## 1.2.0 - 2026-09-27

- Tracing, analytics, and the event sample rate come from `POST /sdk/getConfig`.
- Init options `enableTracing`, `tracesSampleRate`, `enableAnalytics`, and `sampleRate` no longer change that behavior.
- With no cached policy, the SDK sends errors only. A disabled signal stops that signal. A rejected key stops the process.

## 1.1.1

- Previous release on Packagist.
