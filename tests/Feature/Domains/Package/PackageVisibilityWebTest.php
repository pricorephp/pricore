<?php

use App\Domains\Activity\Contracts\Enums\ActivityType;
use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Package\Actions\RecordPackageViewTask;
use App\Domains\Security\Contracts\Enums\AdvisoryMatchType;
use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use App\Models\ActivityLog;
use App\Models\Mirror;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageDownload;
use App\Models\PackageVersion;
use App\Models\Repository;
use App\Models\SecurityAdvisory;
use App\Models\SecurityAdvisoryMatch;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Fakes\FakePackageAccessResolver;

use function Pest\Laravel\actingAs;

/**
 * @param  array<int, array{name: string}>  $items
 * @return array<int, string>
 */
function visibilityTestNames(array $items): array
{
    return collect($items)->pluck('name')->sort()->values()->all();
}

beforeEach(function () {
    Storage::fake('local');
    Queue::fake();

    $this->user = User::factory()->create();
    $this->organization = Organization::factory()->create(['slug' => 'acme', 'owner_uuid' => $this->user->uuid]);
    joinOrganization($this->organization, $this->user, OrganizationRole::Owner);

    $this->repository = Repository::factory()->github()->forOrganization($this->organization)->create();
    $this->mirror = Mirror::factory()->create(['organization_uuid' => $this->organization->uuid]);

    $this->visible = Package::factory()->forOrganization($this->organization)->forRepository($this->repository)->create(['name' => 'acme/visible']);
    $this->hidden = Package::factory()->forOrganization($this->organization)->forRepository($this->repository)->create(['name' => 'acme/hidden']);
    $this->visibleMirrored = Package::factory()->forOrganization($this->organization)->create(['name' => 'vendor/visible', 'mirror_uuid' => $this->mirror->uuid, 'repository_uuid' => null]);
    $this->hiddenMirrored = Package::factory()->forOrganization($this->organization)->create(['name' => 'vendor/hidden', 'mirror_uuid' => $this->mirror->uuid, 'repository_uuid' => null]);

    $this->fakePackageAccessResolver = FakePackageAccessResolver::hiding('acme/hidden', 'vendor/hidden');
});

it('lists and counts only visible packages on the packages page', function () {
    actingAs($this->user)
        ->get('/organizations/acme/packages')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('packages.data', fn ($packages) => visibilityTestNames($packages->all()) === ['acme/visible', 'vendor/visible'])
            ->where('facets.total', 2)
            ->where('facets.sources', fn ($sources) => collect($sources)->pluck('count')->all() === [1, 1]));

    expect($this->fakePackageAccessResolver->actors)->each(fn ($actor) => $actor->toBeInstanceOf(User::class));
});

it('answers a hidden package page with not found', function () {
    actingAs($this->user)->get("/organizations/acme/packages/{$this->visible->uuid}")->assertOk();
    actingAs($this->user)->get("/organizations/acme/packages/{$this->hidden->uuid}")->assertNotFound();
});

it('does not delete a hidden package or its versions', function () {
    $version = PackageVersion::factory()->forPackage($this->hidden)->create();

    actingAs($this->user)->delete("/organizations/acme/packages/{$this->hidden->uuid}/versions/{$version->uuid}")->assertNotFound();
    actingAs($this->user)->delete("/organizations/acme/packages/{$this->hidden->uuid}")->assertNotFound();

    expect($this->hidden->fresh())->not->toBeNull()
        ->and($version->fresh())->not->toBeNull();
});

it('does not publish uploads to a hidden package', function () {
    $this->hidden->update(['is_artifact' => true, 'repository_uuid' => null]);

    $path = tempnam(sys_get_temp_dir(), 'pricore-upload-');
    createTestZip($path, ['composer.json' => json_encode(['name' => 'acme/hidden', 'version' => '1.0.0'])]);
    $archive = fn () => new UploadedFile($path, 'build.zip', 'application/zip', null, true);

    actingAs($this->user)
        ->post("/organizations/acme/packages/{$this->hidden->uuid}/versions", ['archive' => $archive()])
        ->assertNotFound();

    actingAs($this->user)
        ->post('/organizations/acme/packages/upload', ['archive' => $archive()])
        ->assertSessionHasErrors(['archive' => 'The name acme/hidden is already taken in this organization.']);

    expect($this->hidden->versions()->exists())->toBeFalse();
});

it('leaves hidden packages out of search results', function () {
    actingAs($this->user)
        ->getJson('/organizations/acme/search?query=hidden')
        ->assertOk()
        ->assertJsonCount(0, 'packages');

    actingAs($this->user)
        ->getJson('/organizations/acme/search?query=acme')
        ->assertOk()
        ->assertJsonPath('packages.*.name', ['acme/visible']);
});

it('leaves hidden packages out of recently visited', function () {
    app(RecordPackageViewTask::class)->handle($this->user, $this->visible);
    app(RecordPackageViewTask::class)->handle($this->user, $this->hidden);

    actingAs($this->user)
        ->get('/organizations/acme/repositories')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('recentlyVisited.packages', fn ($packages) => visibilityTestNames($packages->all()) === ['acme/visible']));
});

it('shows only visible packages on the organization dashboard', function () {
    $hiddenVersion = PackageVersion::factory()->forPackage($this->hidden)->create(['version' => '1.0.0', 'normalized_version' => '1.0.0.0']);
    $advisory = SecurityAdvisory::factory()->create(['package_name' => 'acme/hidden', 'severity' => AdvisorySeverity::Critical]);
    SecurityAdvisoryMatch::factory()->create([
        'security_advisory_uuid' => $advisory->uuid,
        'package_version_uuid' => $hiddenVersion->uuid,
        'match_type' => AdvisoryMatchType::Direct,
    ]);

    foreach ([$this->visible, $this->hidden] as $package) {
        ActivityLog::factory()->type(ActivityType::PackageCreated)->create([
            'organization_uuid' => $this->organization->uuid,
            'subject_type' => 'package',
            'subject_uuid' => $package->uuid,
            'properties' => ['name' => $package->name],
        ]);
    }

    ActivityLog::factory()->type(ActivityType::PackageRemoved)->create([
        'organization_uuid' => $this->organization->uuid,
        'subject_type' => 'package',
        'subject_uuid' => '00000000-0000-0000-0000-000000000000',
        'properties' => ['name' => 'acme/deleted'],
    ]);

    actingAs($this->user)
        ->get('/organizations/acme')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('stats.packagesCount', 2)
            ->where('repositories.items.0.packagesCount', 1)
            ->loadDeferredProps(fn (AssertableInertia $page) => $page
                ->where('frequentPackages', fn ($packages) => visibilityTestNames($packages->all()) === ['acme/visible', 'vendor/visible'])
                ->where('activityLogs', fn ($activityLogs) => collect($activityLogs)->pluck('properties.name')->sort()->values()->all() === ['acme/deleted', 'acme/visible'])
                ->where('securityStats.totalVulnerabilities', 0)));
});

it('counts only downloads of visible and deleted packages on the organization dashboard', function () {
    PackageDownload::factory()->count(3)->forOrganization($this->organization)->forPackage($this->visible)->create();
    PackageDownload::factory()->count(5)->forOrganization($this->organization)->forPackage($this->hidden)->create();
    PackageDownload::factory()->count(2)->forOrganization($this->organization)->create();

    actingAs($this->user)
        ->get('/organizations/acme')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('stats.totalDownloads', 5)
            ->where('stats.dailyDownloads', fn ($dailyDownloads) => collect($dailyDownloads)->sum('downloads') === 5));
});

it('leaves hidden packages out of the security overview', function () {
    foreach ([$this->visible, $this->hidden] as $package) {
        $version = PackageVersion::factory()->forPackage($package)->create(['version' => '1.0.0', 'normalized_version' => '1.0.0.0']);
        $advisory = SecurityAdvisory::factory()->create(['package_name' => $package->name, 'severity' => AdvisorySeverity::High]);
        SecurityAdvisoryMatch::factory()->create([
            'security_advisory_uuid' => $advisory->uuid,
            'package_version_uuid' => $version->uuid,
            'match_type' => AdvisoryMatchType::Direct,
        ]);
    }

    actingAs($this->user)
        ->get('/organizations/acme/security')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('stats.affectedPackages', 1)
            ->where('stats.totalVulnerabilities', 1)
            ->has('packages', 1)
            ->where('packages.0.packageName', 'acme/visible'));
});

it('lists and counts only visible packages on repository pages', function () {
    actingAs($this->user)
        ->get('/organizations/acme/repositories')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('repositories.0.packagesCount', 1));

    actingAs($this->user)
        ->get("/organizations/acme/repositories/{$this->repository->uuid}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('repository.packagesCount', 1)
            ->where('packages', fn ($packages) => visibilityTestNames($packages->all()) === ['acme/visible']));
});

it('lists and counts only visible packages on mirror settings pages', function () {
    actingAs($this->user)
        ->get('/organizations/acme/settings/mirrors')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('mirrors.0.packagesCount', 1));

    actingAs($this->user)
        ->get("/organizations/acme/settings/mirrors/{$this->mirror->uuid}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('mirror.packagesCount', 1)
            ->where('packages', fn ($packages) => visibilityTestNames($packages->all()) === ['vendor/visible']));
});

it('refuses to delete a repository with packages hidden from the user', function () {
    actingAs($this->user)
        ->from("/organizations/acme/repositories/{$this->repository->uuid}")
        ->delete("/organizations/acme/repositories/{$this->repository->uuid}")
        ->assertRedirect("/organizations/acme/repositories/{$this->repository->uuid}")
        ->assertSessionHas('error', "This repository has packages you can't access, so it can't be deleted.");

    expect($this->repository->fresh())->not->toBeNull()
        ->and($this->hidden->fresh())->not->toBeNull();
});

it('refuses package paths that would remove packages hidden from the user', function () {
    actingAs($this->user)
        ->from("/organizations/acme/repositories/{$this->repository->uuid}/edit")
        ->patch("/organizations/acme/repositories/{$this->repository->uuid}", ['package_paths' => 'packages/*'])
        ->assertRedirect("/organizations/acme/repositories/{$this->repository->uuid}/edit")
        ->assertSessionHas('error', "These package paths would remove packages you can't access.");

    expect($this->repository->fresh()->package_paths)->toBeNull()
        ->and($this->hidden->fresh())->not->toBeNull()
        ->and($this->visible->fresh())->not->toBeNull();
});

it('refuses to delete the packages of a mirror when some are hidden from the user', function () {
    actingAs($this->user)
        ->from('/organizations/acme/settings/mirrors')
        ->delete("/organizations/acme/settings/mirrors/{$this->mirror->uuid}", ['delete_packages' => true])
        ->assertRedirect('/organizations/acme/settings/mirrors')
        ->assertSessionHas('error');

    expect($this->mirror->fresh())->not->toBeNull()
        ->and($this->hiddenMirrored->fresh())->not->toBeNull();

    actingAs($this->user)
        ->delete("/organizations/acme/settings/mirrors/{$this->mirror->uuid}")
        ->assertRedirect('/organizations/acme/settings/mirrors');

    expect($this->mirror->fresh())->toBeNull()
        ->and($this->hiddenMirrored->fresh())->not->toBeNull();
});
