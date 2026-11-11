<?php

return [

    'composer' => [
        // Lets organization admins allow installing their packages without a
        // token. Hosted installs can turn the option off.
        'anonymous_access_enabled' => (bool) env('COMPOSER_ANONYMOUS_ACCESS_ENABLED', true),
    ],

    'mirrors' => [
        // Mirrors that import packages when Composer first asks for them, as
        // needed for Packagist. Hosted installs can turn them off.
        'on_demand_enabled' => (bool) env('MIRROR_ON_DEMAND_ENABLED', true),

        'allowed_private_hosts' => array_values(array_filter(array_map(
            static fn (string $host): string => trim($host),
            explode(',', (string) env('MIRROR_ALLOWED_PRIVATE_HOSTS', '')),
        ))),
    ],

    'git' => [
        'allowed_private_hosts' => array_values(array_filter(array_map(
            static fn (string $host): string => trim($host),
            explode(',', (string) env('GIT_ALLOWED_PRIVATE_HOSTS', '')),
        ))),
    ],

    'uploads' => [
        // Megabytes. PHP's upload_max_filesize and post_max_size, and any proxy
        // body limit in front of Pricore, must allow at least this much.
        'max_size' => (int) env('ARTIFACT_MAX_SIZE', 64),

        'rate_limit_per_minute' => (int) env('ARTIFACT_UPLOAD_RATE_LIMIT', 30),
    ],

    'dist' => [
        'enabled' => env('DIST_ENABLED', true),
        'disk' => env('DIST_DISK', 'local'),
        'signed_url_expiry' => env('DIST_SIGNED_URL_EXPIRY', 30), // minutes, for S3

        // Days to keep archives a branch has moved past, counted from when they
        // stopped being current. Unset keeps them indefinitely, so lock files
        // pinning older commits stay installable.
        'keep_detached_days' => env('DIST_KEEP_DETACHED_DAYS'),

        // Days an archive is kept by retention after it was last downloaded, so
        // lock files still in use stay installable. 0 turns the protection off.
        'keep_downloaded_days' => env('DIST_KEEP_DOWNLOADED_DAYS', 90),
    ],

    'mcp' => [
        'enabled' => env('MCP_ENABLED', true),

        'rate_limit_per_minute' => (int) env('MCP_RATE_LIMIT', 120),
    ],

    // An anonymous daily report of instance-level facts and bucketed counts.
    // See docs/self-hosting/telemetry.md for what it contains.
    'telemetry' => [
        'enabled' => (bool) env('PRICORE_TELEMETRY', true),
        'endpoint' => env('PRICORE_TELEMETRY_URL', 'https://telemetry.pricore.dev/v1/report'),
        'install_method' => env('PRICORE_INSTALL_METHOD', 'source'),
    ],

];
