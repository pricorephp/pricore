<?php

use App\Domains\Mirror\Actions\SyncMirrorPackageVersionAction;
use App\Models\Mirror;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;

beforeEach(function () {
    $this->freezeSecond();
    $this->organization = Organization::factory()->create(['slug' => 'acme']);
    $this->token = organizationAccessToken($this->organization);
});

it('publishes when the registry first saw a revision, whatever the author claims', function () {
    $package = Package::factory()->withoutRepository()->forOrganization($this->organization)->create(['name' => 'acme/tool']);
    $version = PackageVersion::factory()->forPackage($package)->create([
        'version' => '1.0.0',
        'normalized_version' => '1.0.0.0',
        'source_reference' => 'aaa',
        'composer_json' => ['name' => 'acme/tool', 'published-time' => '2020-01-01T00:00:00+00:00'],
        'released_at' => now()->subYear(),
    ]);

    $this->withToken($this->token)->getJson('/acme/p2/acme/tool.json')
        ->assertJsonPath('packages.acme/tool.0.published-time', now()->toIso8601String());

    $this->travel(3)->days();
    $version->update(['readme' => 'Changed']);
    expect($version->refresh()->published_at->isToday())->toBeFalse();

    // A tag moved to another commit is a new release.
    $version->update(['source_reference' => 'bbb']);
    expect($version->refresh()->published_at->isToday())->toBeTrue();
});

it('takes the publication time of mirrored versions from upstream', function (array $dates, ?string $lastSyncedAt, string $expected) {
    $mirror = Mirror::factory()->create(['organization_uuid' => $this->organization->uuid, 'last_synced_at' => $lastSyncedAt]);
    $package = Package::factory()->withoutRepository()->forOrganization($this->organization)->create(['mirror_uuid' => $mirror->uuid])->fresh();

    app(SyncMirrorPackageVersionAction::class)->handle($package, '1.0.0', [
        'name' => $package->name,
        'dist' => ['reference' => 'abc123'],
        ...$dates,
    ]);

    expect($package->versions()->sole()->published_at->toDateString())
        ->toBe($expected === 'now' ? now()->toDateString() : $expected);
})->with([
    'reported upstream' => [['time' => '2020-01-01', 'published-time' => '2024-05-01T10:00:00+00:00'], '2025-01-01', '2024-05-01'],
    'existing release in the first sync' => [['time' => '2020-01-01'], null, '2020-01-01'],
    'appeared after the first sync' => [['time' => '2020-01-01'], '2025-01-01', 'now'],
    'unreadable date' => [['published-time' => 'nonsense'], '2025-01-01', 'now'],
]);

it('keeps the publication time from upstream for versions mirrored before the upgrade', function () {
    $mirror = Mirror::factory()->create(['organization_uuid' => $this->organization->uuid]);
    $create = fn (?string $mirrorUuid, array $composerJson) => PackageVersion::factory()
        ->forPackage(Package::factory()->withoutRepository()->forOrganization($this->organization)->create(['mirror_uuid' => $mirrorUuid]))
        ->create(['released_at' => '2020-01-01', 'published_at' => '2020-01-01', 'composer_json' => $composerJson]);

    $reported = $create($mirror->uuid, ['published-time' => '2024-05-01T10:00:00+02:00']);
    $unreadable = $create($mirror->uuid, ['published-time' => 'nonsense']);
    $unreported = $create($mirror->uuid, []);
    $own = $create(null, ['published-time' => '2024-05-01T10:00:00+02:00']);

    $migration = require database_path('migrations/2026_12_21_210000_add_malware_protection.php');
    (fn () => $this->restoreUpstreamPublicationTimes())->call($migration);

    expect($reported->refresh()->published_at->toIso8601String())->toBe('2024-05-01T08:00:00+00:00')
        ->and($unreadable->refresh()->published_at->toDateString())->toBe('2020-01-01')
        ->and($unreported->refresh()->published_at->toDateString())->toBe('2020-01-01')
        ->and($own->refresh()->published_at->toDateString())->toBe('2020-01-01');
});
