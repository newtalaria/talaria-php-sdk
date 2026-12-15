# Logger levels and hierarchy

Talaria uses a **Logback / Microsoft.Extensions.Logging-style** hierarchy: client `minLevel` is the **default/root**, and scoped loggers can override it (including becoming more verbose). An opt-in hard floor restores the older “raise only” behaviour.

Same semantics apply to the PHP SDK and `@newtalaria/browser`.

---

## Previous behaviour (why it was limiting)

Effective level was:

```text
effectiveLevel = max(clientMinLevel, loggerMinLevel)
```

A child logger could only become **more restrictive**. Configuration like “warning globally, info for Business Directory” was impossible without custom `beforeSend` filtering — the client rejected `info` before it could send.

That matched **sink raise-only** semantics, not how Logback, MEL, Serilog Override, Pino, or Bunyan treat named/child loggers.

---

## New hierarchy

```text
effectiveLevel(logger) =
  logger.assignedMinLevel
  ?? parent.assignedMinLevel   // via child() / with* copying scope
  ?? client.minLevel           // default / root
```

| Knob | Default | Role |
| --- | --- | --- |
| `minLevel` | `debug` (core) / `warning` (Silverstripe YAML) | Default/root for unset scopes; filters **direct** client captures |
| Scoped `minLevel` | unset → inherit | Assigned override — may be higher **or** lower than root |
| `sampleRate` → `beforeSend` | unchanged | After the level gate |

```mermaid
flowchart TD
  Root["Client minLevel = default/root"]
  Scope["Scoped Logger assigned level"]
  Eff["effectiveLevel"]
  Root --> Eff
  Scope --> Eff
  Eff --> Pass[Allow at effective]
  Pass --> Sample[sampleRate]
  Sample --> Before[beforeSend]
```

### Inheritance rules

1. Unset scope → inherits client `minLevel`.
2. Explicit `minLevel` on `logger` / `child` / `withMinLevel` **assigns** (replaces) — does not `max` with the parent.
3. Direct `Talaria::info()` / `client.captureMessage` always use client `minLevel` (they are the root path).
4. Scoped captures skip the client floor (the logger already applied `effectiveLevel`).

### Examples

With `minLevel: warning`:

| Logger | Effective level |
| --- | --- |
| Default / unset | `warning` |
| `logger(['minLevel' => 'info'])` | `info` |
| `child(['minLevel' => 'error'])` | `error` |
| After raise, `child(['minLevel' => 'debug'])` | `debug` |
| Direct `Talaria::info(...)` | filtered (`warning` root) |

---

## Named logger presets

```php
Talaria::init([
    'minLevel' => 'warning',
    'loggers' => [
        'businessDirectory' => [
            'minLevel' => 'info',
            'tags' => ['area' => 'businessDirectory'],
        ],
    ],
    // …
]);

Talaria::logger('businessDirectory')->info('Listing loaded');
Talaria::logger([
    'name' => 'businessDirectory',
    'tags' => ['request' => 'x'],
])->info('…'); // merges tags over the preset
```

Silverstripe YAML:

```yaml
Talaria\SilverStripe\Config:
  minLevel: warning
  loggers:
    businessDirectory:
      minLevel: info
      tags:
        area: businessDirectory
```

---

## Monolog (Approach A)

The Talaria Monolog handler is **out of the hierarchy**. It only respects the **global default** `minLevel` (YAML / client). Per-area verbosity requires Approach B (`Talaria\Logger` or named presets).

---

## Browser parity (`@newtalaria/browser`)

```ts
Talaria.init({
  minLevel: 'warning',
  loggers: {
    businessDirectory: {
      minLevel: 'info',
      tags: { area: 'businessDirectory' },
    },
  },
  // …
});

Talaria.logger('businessDirectory');
Talaria.logger({ name: 'businessDirectory', tags: { request: 'x' } });
```

Option names and inheritance rules match the PHP SDK.
