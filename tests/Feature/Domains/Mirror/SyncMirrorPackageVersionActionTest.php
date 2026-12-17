<?php

use App\Domains\Mirror\Actions\SyncMirrorPackageVersionAction;
use App\Domains\Mirror\Contracts\Enums\SyncVersionResult;
use App\Models\Mirror;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;

use function Pest\Laravel\assertDatabaseHas;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->mirror = Mirror::factory()->create(['organization_uuid' => $this->organization->uuid]);
    $this->package = Package::factory()->withoutRepository()->create([
        'organization_uuid' => $this->organization->uuid,
        'mirror_uuid' => $this->mirror->uuid,
    ]);
    $this->syncMirrorPackageVersionAction = app(SyncMirrorPackageVersionAction::class);
});

it('creates a new package version and returns added', function () {
    $composerJson = [
        'name' => $this->package->name,
        'version' => '1.0.0',
        'dist' => [
            'url' => 'https://example.com/dist/1.0.0.zip',
            'reference' => 'abc123',
        ],
    ];

    $result = $this->syncMirrorPackageVersionAction->handle(
        $this->package,
        '1.0.0',
        $composerJson,
    );

    expect($result)->toBe(SyncVersionResult::Added);

    assertDatabaseHas('package_versions', [
        'package_uuid' => $this->package->uuid,
        'version' => '1.0.0',
        'source_reference' => 'abc123',
    ]);
});

it('skips a version when reference has not changed', function () {
    PackageVersion::factory()->create([
        'package_uuid' => $this->package->uuid,
        'version' => '1.0.0',
        'source_reference' => 'abc123',
    ]);

    $composerJson = [
        'name' => $this->package->name,
        'version' => '1.0.0',
        'dist' => [
            'reference' => 'abc123',
        ],
    ];

    $result = $this->syncMirrorPackageVersionAction->handle(
        $this->package,
        '1.0.0',
        $composerJson,
    );

    expect($result)->toBe(SyncVersionResult::Skipped);
});

it('updates a version when reference has changed', function () {
    PackageVersion::factory()->create([
        'package_uuid' => $this->package->uuid,
        'version' => '1.0.0',
        'source_reference' => 'abc123',
    ]);

    $composerJson = [
        'name' => $this->package->name,
        'version' => '1.0.0',
        'dist' => [
            'reference' => 'def456',
        ],
    ];

    $result = $this->syncMirrorPackageVersionAction->handle(
        $this->package,
        '1.0.0',
        $composerJson,
    );

    expect($result)->toBe(SyncVersionResult::Updated);

    assertDatabaseHas('package_versions', [
        'package_uuid' => $this->package->uuid,
        'version' => '1.0.0',
        'source_reference' => 'def456',
    ]);
});

it('extracts reference from source when dist reference is missing', function () {
    $composerJson = [
        'name' => $this->package->name,
        'version' => '2.0.0',
        'source' => [
            'url' => 'https://github.com/example/repo.git',
            'reference' => '5f3a9c1e',
        ],
    ];

    $result = $this->syncMirrorPackageVersionAction->handle(
        $this->package,
        '2.0.0',
        $composerJson,
    );

    expect($result)->toBe(SyncVersionResult::Added);

    assertDatabaseHas('package_versions', [
        'package_uuid' => $this->package->uuid,
        'version' => '2.0.0',
        'source_reference' => '5f3a9c1e',
        'source_url' => 'https://github.com/example/repo.git',
    ]);
});

it('generates a hash reference when no dist or source reference exists', function () {
    $composerJson = [
        'name' => $this->package->name,
        'version' => '3.0.0',
    ];

    $result = $this->syncMirrorPackageVersionAction->handle(
        $this->package,
        '3.0.0',
        $composerJson,
    );

    expect($result)->toBe(SyncVersionResult::Added);

    $version = PackageVersion::where('package_uuid', $this->package->uuid)
        ->where('version', '3.0.0')
        ->firstOrFail();

    expect($version->source_reference)->toHaveLength(64); // sha256 hash
});

it('normalizes the version string', function () {
    $composerJson = [
        'name' => $this->package->name,
        'version' => '1.2.3',
        'dist' => ['reference' => 'ref'],
    ];

    $this->syncMirrorPackageVersionAction->handle(
        $this->package,
        '1.2.3',
        $composerJson,
    );

    assertDatabaseHas('package_versions', [
        'package_uuid' => $this->package->uuid,
        'version' => '1.2.3',
        'normalized_version' => '1.2.3.0',
    ]);
});

it('hashes references that are not commit hashes', function () {
    $this->syncMirrorPackageVersionAction->handle($this->package, '1.0.0', [
        'name' => $this->package->name,
        'version' => '1.0.0',
        'source' => ['type' => 'svn', 'url' => 'https://svn.example.com/pkg/', 'reference' => 'tags/1.0.0'],
    ]);

    assertDatabaseHas('package_versions', [
        'package_uuid' => $this->package->uuid,
        'version' => '1.0.0',
        'source_reference' => sha1('tags/1.0.0'),
    ]);
});

it('moves a version stored under an unhashed reference to the hashed one', function () {
    PackageVersion::factory()->create([
        'package_uuid' => $this->package->uuid,
        'version' => 'dev-trunk',
        'source_reference' => 'trunk@123',
    ]);

    $result = $this->syncMirrorPackageVersionAction->handle($this->package, 'dev-trunk', [
        'name' => $this->package->name,
        'version' => 'dev-trunk',
        'source' => ['type' => 'svn', 'reference' => 'trunk@123'],
    ]);

    expect($result)->toBe(SyncVersionResult::Updated)
        ->and(PackageVersion::query()->sole()->source_reference)->toBe(sha1('trunk@123'));
});

it('hashes a commit hash followed by a newline', function () {
    $this->syncMirrorPackageVersionAction->handle($this->package, '1.0.0', [
        'name' => $this->package->name,
        'version' => '1.0.0',
        'dist' => ['reference' => "abc123\n"],
    ]);

    expect(PackageVersion::query()->sole()->source_reference)->toBe(sha1("abc123\n"));
});
