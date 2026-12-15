# talaria/laravel

[![Latest Version](https://img.shields.io/packagist/v/talaria/laravel.svg)](https://packagist.org/packages/talaria/laravel)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

Laravel 10 / 11 / 12 / 13 adapter for [Talaria](https://www.newtalaria.com).

**Docs:** [Laravel guide](https://www.newtalaria.com/docs/sdk/laravel) · [Project configuration](https://www.newtalaria.com/docs/configuration)

## Install

PHP 8.1+ and Laravel 10, 11, 12, or 13.

```bash
composer require talaria/laravel:^3.0
```

### Dev channel

To track `main` before GA, require both packages from your root `composer.json` (Composer ignores stability flags declared inside dependencies):

```bash
composer require talaria/laravel:dev-main talaria/talaria:dev-main
```

`dev-main` moves on every push — pin `dev-main#<sha>` for reproducible builds. Stable 3.x tags (`^3.0`) remain available.

Set a secret key. Leave `TALARIA_URL` empty to use `https://ingest-<cell>.newtalaria.com` from that key:

```env
TALARIA_API_KEY=tal_sk_prod_nz1_…
TALARIA_BROWSER_API_KEY=tal_pk_prod_nz1_…
TALARIA_RELEASE=1.4.2
```

`TALARIA_RELEASE` is optional. In GitHub Actions or GitLab the SDK sends `<ref>@<shortsha>` when it is unset. See [Releases](https://www.newtalaria.com/docs/guides/releases).

Do not call `Talaria::init()` yourself. Tracing and analytics follow Project settings. A missing or malformed key never breaks the app: the client is disabled and one warning goes to the Laravel log.

HTML responses on the `web` middleware group load `@newtalaria/browser` from jsDelivr (`TALARIA_BROWSER_SDK_VERSION`, default `0.6.0`). Replay, heatmaps, and web vitals start only when the project allows them. Set `TALARIA_BROWSER=false` to skip the script. The injected key is `browser_api_key` (`TALARIA_BROWSER_API_KEY`) and must be a `tal_pk_` key. The server `tal_sk_` key is not injected.

## License

MIT
