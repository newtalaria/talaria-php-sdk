<?php

// Emits sdk-options.json (CFG-7) for the docs configuration pages.
// The option table below is the documented surface; the script fails when it
// and the Config constructor's array shape disagree, so neither can drift.
// Laravel keys come from packages/laravel/config/talaria.php.
// Run: php scripts/sdk-options.php [--check]

declare(strict_types=1);

$root = dirname(__DIR__);

// Options the server policy controls; passing them has no effect.
$policy = ['sampleRate', 'enableTracing', 'tracesSampleRate', 'enableAnalytics'];

/** name => [type, default, env, description] */
$table = [
    'apiKey' => ['string', null, 'TALARIA_API_KEY', 'Secret key (tal_sk_). The key decides the environment and the ingest host. Missing or invalid: Talaria is disabled with one warning.'],
    'url' => ['string', 'from the key', 'TALARIA_URL', 'Ingest origin. Set it for the local stack or a self-hosted cell.'],
    'release' => ['string', 'CI commit, then none', 'TALARIA_RELEASE', 'Release name, <service>@<sha7> by default from CI variables.'],
    'commitSha' => ['string', 'from CI', 'TALARIA_COMMIT_SHA', 'Commit for the release when release is not set.'],
    'serviceName' => ['string', 'php', 'TALARIA_SERVICE_NAME (then OTEL_SERVICE_NAME)', 'service.name on events, analytics and spans.'],
    'serviceVersion' => ['string', 'the release', 'TALARIA_SERVICE_VERSION', 'service.version on events, analytics and spans.'],
    'minLevel' => ['string|SeverityLevel', 'debug', null, 'Lowest severity the SDK sends.'],
    'loggers' => ['array<string, array{minLevel?, tags?}>', '[]', null, 'Named logger presets for Talaria::logger(name).'],
    'tags' => ['array<string, string>', '[]', null, 'Tags on every event.'],
    'beforeSend' => ['callable|null', null, null, 'Change or drop (return null) an event before it is sent. Runs after the default scrubber.'],
    'ignoreErrors' => ['list<string>', '[]', null, 'Drop events whose message matches.'],
    'ignoreUrls' => ['list<string>', '[]', null, 'Drop events from matching request URLs.'],
    'scrubFields' => ['list<string>', '[]', null, 'Extra key names whose values become [Filtered] in tags, extra and breadcrumbs, on top of the built-in list. Case and separators are ignored; a key that ends with a name matches.'],
    'maxBatchSize' => ['int', '50', null, 'Events per /v1/events request.'],
    'flushIntervalMs' => ['int', '2000', null, 'Longest an event waits before a partial batch is sent; 0 sends at shutdown or flush().'],
    'httpTimeoutSeconds' => ['float', '3.0', null, 'Timeout for one ingest request (at least 0.5).'],
    'defaultIntegrations' => ['bool', 'true', null, 'Install the error and shutdown handlers.'],
    'userId' => ['string|null', null, null, 'User id on every event.'],
    'anonymousId' => ['string|null', null, null, 'Visitor id for analytics.'],
    'sessionId' => ['string|null', null, null, 'Session id on every event.'],
];

$config = (string) file_get_contents($root . '/packages/talaria/src/Config.php');
if (!preg_match('/@param array\{(.*?)\} \$options/s', $config, $shape)) {
    fwrite(STDERR, "Config options shape not found\n");
    exit(1);
}
preg_match_all('/^\s*\*\s+(\w+)\?:/m', $shape[1], $names);
$code = array_values(array_diff($names[1], $policy));
$documented = array_keys($table);
$missing = array_diff($code, $documented);
$extra = array_diff($documented, $code);
if ($missing !== [] || $extra !== []) {
    fwrite(STDERR, 'Option table out of sync with Config: missing [' . implode(', ', $missing) . '], not in Config [' . implode(', ', $extra) . "]\n");
    exit(1);
}
$options = [];
foreach ($table as $name => [$type, $default, $env, $description]) {
    $options[] = ['name' => $name, 'type' => $type, 'required' => $name === 'apiKey', 'default' => $default, 'env' => $env, 'description' => $description];
}

$laravel = [];
$laravelConfig = (string) file_get_contents($root . '/packages/laravel/config/talaria.php');
preg_match_all("/^\s*'(\w+)'\s*=>\s*(.+),\s*$/m", $laravelConfig, $rows, PREG_SET_ORDER);
foreach ($rows as [, $key, $expr]) {
    $envName = preg_match("/env\('([A-Z_]+)'/", $expr, $e) ? $e[1] : null;
    $laravel[] = ['key' => $key, 'env' => $envName, 'expression' => $expr];
}

$out = [
    'schemaVersion' => 1,
    'repo' => 'newtalaria/talaria-php-sdk',
    'generatedBy' => 'scripts/sdk-options.php',
    'packages' => [
        'talaria/talaria' => ['version' => 'dev-main', 'role' => 'server', 'options' => $options, 'policyControlled' => $policy],
        'talaria/laravel' => ['version' => 'dev-main', 'role' => 'server', 'optionsFrom' => 'talaria/talaria', 'config' => $laravel],
        'talaria/silverstripe' => ['version' => 'dev-main', 'role' => 'server', 'optionsFrom' => 'talaria/talaria'],
    ],
];
$text = json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
$target = $root . '/sdk-options.json';
if (in_array('--check', $argv, true)) {
    if (!is_file($target) || file_get_contents($target) !== $text) {
        fwrite(STDERR, "sdk-options.json is stale: run php scripts/sdk-options.php\n");
        exit(1);
    }
    echo "sdk-options.json is current\n";
    exit(0);
}
file_put_contents($target, $text);
echo 'wrote sdk-options.json (' . count($options) . " options)\n";
