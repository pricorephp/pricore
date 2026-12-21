<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $this->originalTrustedProxies = $_SERVER['TRUSTED_PROXIES'] ?? null;

    Route::get('/_test/client', fn (Request $request) => [
        'ip' => $request->ip(),
        'scheme' => $request->getScheme(),
    ]);
});

afterEach(function () {
    if ($this->originalTrustedProxies === null) {
        unset($_SERVER['TRUSTED_PROXIES']);
    } else {
        $_SERVER['TRUSTED_PROXIES'] = $this->originalTrustedProxies;
    }

    Request::setTrustedProxies([], Request::getTrustedHeaderSet());
});

it('resolves the client from forwarded headers of trusted proxies only', function (string $trustedProxies, string $remoteAddress, bool $trusted) {
    $_SERVER['TRUSTED_PROXIES'] = $trustedProxies;
    config(['trustedproxy' => require config_path('trustedproxy.php')]);

    $this->call('GET', 'http://localhost/_test/client', server: [
        'REMOTE_ADDR' => $remoteAddress,
        'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ])->assertOk()->assertExactJson([
        'ip' => $trusted ? '203.0.113.7' : $remoteAddress,
        'scheme' => $trusted ? 'https' : 'http',
    ]);
})->with([
    'single IP' => ['10.0.0.1', '10.0.0.1', true],
    'single IP, other address' => ['10.0.0.1', '10.0.0.2', false],
    'list, exact IP' => ['10.0.0.1,172.16.0.0/12', '10.0.0.1', true],
    'list, inside CIDR range' => ['10.0.0.1,172.16.0.0/12', '172.20.0.5', true],
    'list, outside CIDR range' => ['10.0.0.1,172.16.0.0/12', '192.168.0.1', false],
    'list with whitespace and empty entries' => [' 10.0.0.1 , 172.16.0.0/12 ,', '172.20.0.5', true],
    'wildcard' => ['*', '198.51.100.1', true],
    'wildcard with whitespace' => [' * ', '198.51.100.1', true],
    'empty' => ['', '10.0.0.1', false],
    'only whitespace' => [' ', '10.0.0.1', false],
]);
