<?php

use App\Domains\Token\Contracts\Enums\TokenScope;
use App\Models\AccessToken;
use App\Models\Mirror;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Fakes\FakePackageAccessResolver;

beforeEach(function () {
    Storage::fake('local');
    Queue::fake();

    $this->organization = Organization::factory()->create(['slug' => 'acme']);

    $plainToken = Str::random(64);
    $this->accessToken = AccessToken::factory()
        ->forOrganization($this->organization)
        ->withPlainToken($plainToken)
        ->neverExpires()
        ->create();
    $this->composerHeaders = ['Authorization' => "Bearer {$plainToken}"];

    $this->createPackage = function (string $name, array $attributes = []): Package {
        $package = Package::factory()->forOrganization($this->organization)->create(['name' => $name, ...$attributes]);
        $distPath = "acme/{$name}/1.0.0_abc123.zip";
        Storage::disk('local')->put($distPath, 'zip-contents');

        foreach (['1.0.0' => '1.0.0.0', 'dev-main' => 'dev-main'] as $version => $normalizedVersion) {
            PackageVersion::factory()->forPackage($package)->create([
                'version' => $version,
                'normalized_version' => $normalizedVersion,
                'source_reference' => 'abc123',
                'dist_url' => url("/acme/dists/{$name}/{$version}/abc123.zip"),
                'dist_path' => $distPath,
            ]);
        }

        return $package;
    };

    ($this->createPackage)('acme/visible');
    ($this->createPackage)('acme/hidden');

    $this->fakePackageAccessResolver = FakePackageAccessResolver::hiding('acme/hidden');

    baseUrlServedSinceLongAgo();
});

it('lists only visible packages in packages.json', function () {
    $this->withHeaders($this->composerHeaders)
        ->getJson('/acme/packages.json')
        ->assertOk()
        ->assertJsonPath('available-packages', ['acme/visible']);

    expect($this->fakePackageAccessResolver->actors)->each(fn ($actor) => $actor->toBeInstanceOf(AccessToken::class));
});

it('answers metadata of a hidden package like a missing one', function (string $suffix) {
    $this->withHeaders($this->composerHeaders)
        ->getJson("/acme/p2/acme/visible{$suffix}.json")
        ->assertOk()
        ->assertJsonPath('packages.acme/visible.0.name', 'acme/visible');

    $hidden = $this->withHeaders($this->composerHeaders)->getJson("/acme/p2/acme/hidden{$suffix}.json");
    $missing = $this->withHeaders($this->composerHeaders)->getJson("/acme/p2/acme/missing{$suffix}.json");

    $hidden->assertNotFound()->assertDontSee('acme/hidden');
    expect($hidden->getContent())->toBe($missing->getContent());
})->with(['tagged' => '', 'dev' => '~dev']);

it('answers a dist download of a hidden package like a missing one', function () {
    $this->withHeaders($this->composerHeaders)
        ->get('/acme/dists/acme/visible/1.0.0/abc123.zip')
        ->assertOk();

    $hidden = $this->withHeaders($this->composerHeaders)->getJson('/acme/dists/acme/hidden/1.0.0/abc123.zip');
    $missing = $this->withHeaders($this->composerHeaders)->getJson('/acme/dists/acme/missing/1.0.0/abc123.zip');

    $hidden->assertNotFound();
    expect($hidden->getContent())->toBe($missing->getContent());
});

it('hides packages from anonymous requests, asking about a null actor', function () {
    $this->organization->update(['anonymous_access_enabled' => true]);

    $this->getJson('/acme/packages.json')->assertJsonPath('available-packages', ['acme/visible']);
    $this->getJson('/acme/p2/acme/hidden.json')->assertNotFound();
    $this->get('/acme/dists/acme/hidden/1.0.0/abc123.zip')->assertNotFound();
    $this->get('/acme/dists/acme/visible/1.0.0/abc123.zip')->assertOk();

    expect($this->fakePackageAccessResolver->actors)->each->toBeNull();
});

it('does not serve a hidden package that an on-demand mirror hands back', function () {
    Http::preventStrayRequests();

    $mirror = Mirror::factory()->onDemand()->create(['organization_uuid' => $this->organization->uuid]);
    ($this->createPackage)('vendor/mirrored', ['mirror_uuid' => $mirror->uuid]);
    $this->fakePackageAccessResolver->hiddenPackageNames[] = 'vendor/mirrored';

    $this->withHeaders($this->composerHeaders)
        ->getJson('/acme/p2/vendor/mirrored.json')
        ->assertNotFound()
        ->assertDontSee('vendor/mirrored');
});

it('does not publish to a hidden package and answers like a missing one', function () {
    Package::query()->where('name', 'acme/hidden')->update(['is_artifact' => true]);

    $plainToken = Str::random(64);
    AccessToken::factory()
        ->forOrganization($this->organization)
        ->withPlainToken($plainToken)
        ->neverExpires()
        ->withScopes([TokenScope::Composer, TokenScope::WritePackages])
        ->create();

    $upload = function (string $name): UploadedFile {
        $path = tempnam(sys_get_temp_dir(), 'pricore-upload-');
        createTestZip($path, ['composer.json' => json_encode(['name' => $name, 'version' => '2.0.0'])]);

        return new UploadedFile($path, 'build.zip', 'application/zip', null, true);
    };

    $hidden = $this->withHeaders(['Authorization' => "Bearer {$plainToken}"])
        ->post('/acme/api/packages/upload', ['archive' => $upload('acme/hidden')]);

    $hidden->assertNotFound()
        ->assertJsonPath('message', 'Package acme/hidden does not exist. An admin can create it by uploading its first version in Pricore.');

    expect(PackageVersion::query()->where('version', '2.0.0')->exists())->toBeFalse();
});
