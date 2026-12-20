<?php

use App\Domains\Token\Contracts\Enums\TokenScope;
use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageDownload;
use App\Models\PackageVersion;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');

    $this->organization = Organization::factory()->create([
        'slug' => 'acme',
        'anonymous_access_enabled' => true,
    ]);

    $this->package = Package::factory()
        ->for($this->organization, 'organization')
        ->create(['name' => 'acme/test-package']);

    $distPath = 'acme/acme/test-package/1.0.0_abc123def456.zip';
    Storage::disk('local')->put($distPath, 'fake-zip-content');

    PackageVersion::factory()
        ->for($this->package)
        ->create([
            'version' => '1.0.0',
            'normalized_version' => '1.0.0.0',
            'source_reference' => 'abc123def456',
            'dist_url' => url('/acme/dists/acme/test-package/1.0.0/abc123def456.zip'),
            'dist_path' => $distPath,
            'dist_shasum' => sha1('fake-zip-content'),
        ]);

    baseUrlServedSinceLongAgo();
});

it('serves metadata and archives without a token', function () {
    $this->getJson('/acme/packages.json')->assertOk();

    $this->getJson('/acme/p2/acme/test-package.json')
        ->assertOk()
        ->assertJsonPath('packages.acme/test-package.0.version', '1.0.0');

    $this->get('/acme/dists/acme/test-package/1.0.0/abc123def456.zip')->assertOk();
});

it('records download notifications without a token', function () {
    $this->postJson('/acme/notify-batch', [
        'downloads' => [['name' => 'acme/test-package', 'version' => '1.0.0.0']],
    ])->assertNoContent();

    expect(PackageDownload::query()->where('package_uuid', $this->package->uuid)->count())->toBe(1);
});

it('ignores anonymous notifications for packages the organization does not have', function () {
    $this->postJson('/acme/notify-batch', [
        'downloads' => [
            ['name' => 'acme/test-package', 'version' => '1.0.0.0'],
            ['name' => 'acme/made-up', 'version' => '1.0.0.0'],
        ],
    ])->assertNoContent();

    expect(PackageDownload::query()->pluck('package_name')->all())->toBe(['acme/test-package']);
});

it('limits anonymous download notifications', function () {
    $payload = ['downloads' => [['name' => 'acme/test-package', 'version' => '1.0.0.0']]];

    foreach (range(1, 60) as $attempt) {
        $this->postJson('/acme/notify-batch', $payload)->assertNoContent();
    }

    $this->postJson('/acme/notify-batch', $payload)->assertTooManyRequests();

    AccessToken::factory()->forOrganization($this->organization)->withPlainToken('valid-token')->neverExpires()->create();

    $this->postJson('/acme/notify-batch', $payload, ['Authorization' => 'Bearer valid-token'])->assertNoContent();
});

it('serves security advisories without a token', function () {
    $this->postJson('/acme/api/security-advisories', ['packages' => ['acme/test-package']])
        ->assertOk();
});

it('falls back to anonymous access when the credentials are not valid here', function (string $header) {
    $otherOrganization = Organization::factory()->create();
    AccessToken::factory()->forOrganization($otherOrganization)->withPlainToken('other-organization-token')->neverExpires()->create();
    AccessToken::factory()->forOrganization($this->organization)->withPlainToken('expired-token')->expired()->create();
    AccessToken::factory()->forOrganization($this->organization)->withPlainToken('api-only-token')->neverExpires()
        ->withScopes([TokenScope::ReadPackages->value])->create();

    $this->getJson('/acme/packages.json', ['Authorization' => $header])->assertOk();
})->with([
    'unknown token' => 'Bearer does-not-exist',
    'token of another organization' => 'Bearer other-organization-token',
    'expired token' => 'Bearer expired-token',
    'token without composer access' => 'Bearer api-only-token',
]);

it('still records the use of a valid token', function () {
    $accessToken = AccessToken::factory()
        ->forOrganization($this->organization)
        ->withPlainToken('valid-token')
        ->neverExpires()
        ->create(['last_used_at' => null]);

    $this->getJson('/acme/packages.json', ['Authorization' => 'Bearer valid-token'])->assertOk();

    expect($accessToken->fresh()->last_used_at)->not->toBeNull();
});

it('requires a token when the organization has not enabled anonymous access', function () {
    $this->organization->update(['anonymous_access_enabled' => false]);

    $this->getJson('/acme/packages.json')->assertUnauthorized();
    $this->getJson('/acme/p2/acme/test-package.json')->assertUnauthorized();
    $this->get('/acme/dists/acme/test-package/1.0.0/abc123def456.zip')->assertUnauthorized();
    $this->postJson('/acme/notify-batch', ['downloads' => []])->assertUnauthorized();
});

it('only applies to the organization that enabled it', function () {
    Organization::factory()->create(['slug' => 'private-org']);

    $this->getJson('/private-org/packages.json')->assertUnauthorized();
});

it('requires a token when anonymous access is turned off for the instance', function () {
    config(['pricore.composer.anonymous_access_enabled' => false]);

    $this->getJson('/acme/packages.json')->assertUnauthorized();
    $this->get('/acme/dists/acme/test-package/1.0.0/abc123def456.zip')->assertUnauthorized();
});

it('still requires a token to publish', function () {
    Queue::fake();

    $this->postJson('/acme/api/packages/upload', [
        'archive' => UploadedFile::fake()->create('build.zip', 1, 'application/zip'),
    ])->assertUnauthorized();
});
