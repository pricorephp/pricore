<?php

$trustedProxies = array_values(array_filter(array_map(
    static fn (string $proxy): string => trim($proxy),
    explode(',', (string) env('TRUSTED_PROXIES', '')),
)));

return [

    // Read by Laravel's TrustProxies middleware on each request. It can't be set
    // in bootstrap/app.php, which runs before .env is loaded. Keep an empty list
    // rather than null: Laravel trusts every proxy on some platforms when null.
    'proxies' => $trustedProxies === ['*'] ? '*' : $trustedProxies,

];
