# talaria/silverstripe

[![Latest Version](https://img.shields.io/packagist/v/talaria/silverstripe.svg)](https://packagist.org/packages/talaria/silverstripe)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

Silverstripe 4.13+ / 5 / 6 adapter for [Talaria](https://www.newtalaria.com).

**Docs:** [Silverstripe guide](https://www.newtalaria.com/docs/sdk/silverstripe) · [Project configuration](https://www.newtalaria.com/docs/configuration)

## Install

PHP 8.1+ and Silverstripe 4.13, 5, or 6.

```bash
composer require talaria/silverstripe:^3.0
```

### Dev channel

To track `main` before GA, require both packages from your root `composer.json` (Composer ignores stability flags declared inside dependencies):

```bash
composer require talaria/silverstripe:dev-main talaria/talaria:dev-main
```

`dev-main` moves on every push — pin `dev-main#<sha>` for reproducible builds. Stable 3.x tags (`^3.0`) remain available.

Set a secret key, then flush. Leave `TALARIA_URL` empty to use `https://ingest-<cell>.newtalaria.com` from that key:

```bash
TALARIA_API_KEY="tal_sk_prod_nz1_…"
# Publishable key for the injected browser SDK (config key browser_api_key).
# TALARIA_BROWSER_API_KEY="tal_pk_prod_nz1_…"
```

```bash
vendor/bin/sake dev/build flush=1
```

Optional YAML for log level, service name, and browser inject is in the [Silverstripe guide](https://www.newtalaria.com/docs/sdk/silverstripe). Tracing and analytics follow Project settings.

## SiteHost

`vendor/bin/talaria-sitehost install` reads `talaria/sitehost/monitors.json` and reconciles one crontab block and the supervisord probe. Registration uses a `tal_sk_` key on `POST /v1/monitors/{slug}/check-ins` with `rotateMonitorToken: true` when a new token is needed. Bad lines in `.talaria-monitor-tokens` are dropped and those jobs re-register; HTTP 429 during registration is retried twice using `Retry-After` (or 61 seconds when absent). Cron jobs run via `vendor/bin/talaria-cron-run` with `TALARIA_APP_PATH` set to the application root (the crontab line passes it explicitly because Composer may expose the runner through a symlink). The runner sources `<app>/.talaria-cron-env` (written at install and refreshed when `talaria-sitehost-probe` starts) without overriding `TALARIA_MONITOR_TOKEN`, `TALARIA_URL`, or `TALARIA_APP_PATH` from the crontab line. It sends `in_progress` / `ok` / `error` check-ins with the per-job `tal_mon_` token on `POST /v1/check-ins`, and includes exit code plus stderr tail on failures (including when stderr is not valid UTF-8). The env snapshot excludes monitor tokens; when the probe runs as root it `chown`s the snapshot to the app directory owner so the cron user can read it. A second install reuses valid monitor tokens. Restart the container (or supervisord probe) to refresh environment snapshots without redeploying. The SiteHost deploy action runs install, and that action also installs the log collector.

## License

MIT