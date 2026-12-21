<?php

use App\Domains\Token\Services\AccessTokenResolver;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class);

it('prints a Composer command with the token as password', function (string $appUrl, string $host) {
    config(['app.url' => $appUrl]);
    $organization = Organization::factory()->create();

    $exitCode = Artisan::call('token:create', [
        '--organization' => $organization->slug,
        '--name' => 'CI',
        '--expires' => 'never',
        '--no-interaction' => true,
    ]);

    expect($exitCode)->toBe(0);

    $pattern = '/^\s*composer config --global --auth http-basic\.'.preg_quote($host, '/').' token (\S+)$/m';

    expect(preg_match($pattern, Artisan::output(), $matches))->toBe(1)
        ->and(app(AccessTokenResolver::class)->findAccessToken($matches[1])?->organization_uuid)
        ->toBe($organization->uuid);
})->with([
    'without port' => ['https://pricore.example.com', 'pricore.example.com'],
    'with port' => ['http://localhost:8134', 'localhost:8134'],
]);

it('prints the Composer command for a user-scoped token', function () {
    config(['app.url' => 'https://pricore.example.com']);
    $user = User::factory()->create();

    $this->artisan('token:create', ['--user' => $user->uuid, '--name' => 'Laptop', '--expires' => 'never'])
        ->expectsQuestion('Token type', 'user')
        ->expectsOutputToContain('composer config --global --auth http-basic.pricore.example.com token ')
        ->assertSuccessful();

    expect($user->accessTokens()->count())->toBe(1);
});
