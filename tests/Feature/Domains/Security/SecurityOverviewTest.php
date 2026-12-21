<?php

use App\Domains\Security\Contracts\Enums\AdvisoryMatchType;
use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use App\Models\AdvisorySyncMetadata;
use App\Models\Mirror;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\SecurityAdvisory;
use App\Models\SecurityAdvisoryMatch;
use App\Models\User;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->organization = Organization::factory()->create([
        'owner_uuid' => $this->user->uuid,
    ]);
    $this->organization->members()->attach($this->user->uuid, [
        'role' => 'owner',
        'uuid' => (string) Str::uuid(),
    ]);
});

it('shows security overview page with vulnerability stats', function () {
    $package = Package::factory()->create([
        'organization_uuid' => $this->organization->uuid,
        'name' => 'acme/package',
    ]);

    $version = PackageVersion::factory()->create([
        'package_uuid' => $package->uuid,
    ]);

    $advisory = SecurityAdvisory::factory()->create([
        'package_name' => 'acme/package',
        'severity' => AdvisorySeverity::Critical,
    ]);

    SecurityAdvisoryMatch::factory()->create([
        'security_advisory_uuid' => $advisory->uuid,
        'package_version_uuid' => $version->uuid,
        'match_type' => AdvisoryMatchType::Direct,
    ]);

    $response = $this->actingAs($this->user)
        ->get("/organizations/{$this->organization->slug}/security");

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->component('organizations/security/index')
        ->has('stats')
        ->where('stats.totalVulnerabilities', 1)
        ->where('stats.criticalCount', 1)
        ->has('packages', 1)
    );
});

it('shows empty state when no vulnerabilities', function () {
    $response = $this->actingAs($this->user)
        ->get("/organizations/{$this->organization->slug}/security");

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->where('stats.totalVulnerabilities', 0)
        ->has('packages', 0)
    );
});

it('filters by severity', function () {
    $package = Package::factory()->create([
        'organization_uuid' => $this->organization->uuid,
    ]);

    $version = PackageVersion::factory()->create([
        'package_uuid' => $package->uuid,
    ]);

    $criticalAdvisory = SecurityAdvisory::factory()->create([
        'severity' => AdvisorySeverity::Critical,
    ]);

    $lowAdvisory = SecurityAdvisory::factory()->create([
        'severity' => AdvisorySeverity::Low,
    ]);

    SecurityAdvisoryMatch::factory()->create([
        'security_advisory_uuid' => $criticalAdvisory->uuid,
        'package_version_uuid' => $version->uuid,
    ]);

    SecurityAdvisoryMatch::factory()->create([
        'security_advisory_uuid' => $lowAdvisory->uuid,
        'package_version_uuid' => $version->uuid,
    ]);

    $response = $this->actingAs($this->user)
        ->get("/organizations/{$this->organization->slug}/security?severity=critical");

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->has('packages', 1)
    );
});

it('only shows vulnerabilities for the current organization', function () {
    $otherOrg = Organization::factory()->create();
    $otherPackage = Package::factory()->create([
        'organization_uuid' => $otherOrg->uuid,
    ]);
    $otherVersion = PackageVersion::factory()->create([
        'package_uuid' => $otherPackage->uuid,
    ]);
    $advisory = SecurityAdvisory::factory()->create();
    SecurityAdvisoryMatch::factory()->create([
        'security_advisory_uuid' => $advisory->uuid,
        'package_version_uuid' => $otherVersion->uuid,
    ]);

    $response = $this->actingAs($this->user)
        ->get("/organizations/{$this->organization->slug}/security");

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->where('stats.totalVulnerabilities', 0)
        ->has('packages', 0)
    );
});

it('filters by own or mirrored packages and labels mirrored ones', function () {
    $mirror = Mirror::factory()->create(['organization_uuid' => $this->organization->uuid, 'name' => 'Packagist']);
    $own = Package::factory()->create(['organization_uuid' => $this->organization->uuid, 'name' => 'acme/own']);
    $mirrored = Package::factory()->create([
        'organization_uuid' => $this->organization->uuid,
        'mirror_uuid' => $mirror->uuid,
        'name' => 'vendor/mirrored',
    ]);

    foreach ([$own, $mirrored] as $package) {
        SecurityAdvisoryMatch::factory()->create([
            'security_advisory_uuid' => SecurityAdvisory::factory()->create(['package_name' => $package->name])->uuid,
            'package_version_uuid' => PackageVersion::factory()->create(['package_uuid' => $package->uuid])->uuid,
            'match_type' => AdvisoryMatchType::Direct,
        ]);
    }

    $packages = fn (array $query) => $this->actingAs($this->user)
        ->get(route('organizations.security.index', [$this->organization, ...$query]))
        ->assertOk()
        ->viewData('page')['props']['packages'];

    expect(collect($packages([]))->pluck('mirrorName', 'packageName')->all())
        ->toEqualCanonicalizing(['acme/own' => null, 'vendor/mirrored' => 'Packagist'])
        ->and(collect($packages(['source' => 'own']))->pluck('packageName')->all())->toBe(['acme/own'])
        ->and(collect($packages(['source' => 'mirror']))->pluck('packageName')->all())->toBe(['vendor/mirrored'])
        ->and($packages(['source' => 'bogus']))->toHaveCount(2);

    $this->actingAs($this->user)
        ->get(route('organizations.security.index', $this->organization))
        ->assertInertia(fn ($page) => $page->where('hasMirrors', true));
});

it('does not resurrect a vulnerable release after a safe semantic successor', function () {
    $package = Package::factory()->forOrganization($this->organization)->create();
    $old = PackageVersion::factory()->forPackage($package)->create(['version' => '9.0.0', 'normalized_version' => '9.0.0.0']);
    SecurityAdvisoryMatch::factory()->create(['package_version_uuid' => $old->uuid]);
    PackageVersion::factory()->forPackage($package)->create(['version' => '10.0.0', 'normalized_version' => '10.0.0.0']);

    $this->actingAs($this->user)->get("/organizations/{$this->organization->slug}/security")
        ->assertInertia(fn ($page) => $page->where('stats.totalVulnerabilities', 0)->has('packages', 0));
});

it('counts dependency matches on dev-only packages unless they are mirrored', function () {
    foreach ([null, Mirror::factory()->forOrganization($this->organization)->create()->uuid] as $mirror) {
        $package = Package::factory()->withoutRepository()->forOrganization($this->organization)->create(['mirror_uuid' => $mirror]);
        $dev = PackageVersion::factory()->forPackage($package)->create(['version' => 'dev-main', 'normalized_version' => 'dev-main']);
        SecurityAdvisoryMatch::factory()->create([
            'package_version_uuid' => $dev->uuid,
            'match_type' => AdvisoryMatchType::Dependency,
            'dependency_name' => 'acme/example',
        ]);
    }

    $this->actingAs($this->user)->get("/organizations/{$this->organization->slug}/security")
        ->assertInertia(fn ($page) => $page->where('stats.totalVulnerabilities', 1)->has('packages', 1)
            ->where('packages.0.mirrorName', null)
            ->reloadOnly(['packages', 'filters'], fn ($reload) => $reload->has('packages', 1)->missing('stats')));
});

it('counts and filters advisories of unknown severity', function () {
    $version = PackageVersion::factory()->forPackage(
        Package::factory()->create(['organization_uuid' => $this->organization->uuid]),
    )->create();

    SecurityAdvisoryMatch::factory()->create([
        'security_advisory_uuid' => SecurityAdvisory::factory()->create(['severity' => AdvisorySeverity::Unknown])->uuid,
        'package_version_uuid' => $version->uuid,
    ]);

    $this->actingAs($this->user)
        ->get("/organizations/{$this->organization->slug}/security?severity=unknown")
        ->assertInertia(fn ($page) => $page
            ->where('stats.unknownCount', 1)
            ->where('packages.0.unknownCount', 1)
        );
});

it('reports how current the advisories are', function (?array $metadata, bool $synced, bool $isStale, bool $lastSyncFailed) {
    if ($metadata !== null) {
        AdvisorySyncMetadata::create(array_map(fn (int $hours) => now()->subHours($hours), $metadata));
    }

    foreach (['', '/security'] as $path) {
        $this->actingAs($this->user)
            ->get("/organizations/{$this->organization->slug}{$path}")
            ->assertInertia(fn ($page) => $page
                ->where('advisorySyncStatus.lastSyncedAt', fn (?string $lastSyncedAt) => ($lastSyncedAt !== null) === $synced)
                ->where('advisorySyncStatus.isStale', $isStale)
                ->where('advisorySyncStatus.lastSyncFailed', $lastSyncFailed)
            );
    }
})->with([
    'never synced' => [null, false, false, false],
    'first sync failed' => [['last_failed_at' => 1], false, false, true],
    'current' => [['last_synced_at' => 4], true, false, false],
    'last sync failed' => [['last_synced_at' => 5, 'last_failed_at' => 1], true, false, true],
    'stale' => [['last_synced_at' => 13], true, true, false],
]);
