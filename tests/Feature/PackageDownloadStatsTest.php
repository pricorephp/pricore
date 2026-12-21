<?php

use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageDownload;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses()->group('packages', 'downloads');

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->organization = Organization::factory()->create();
    $this->organization->members()->attach($this->user->uuid, [
        'uuid' => Str::uuid()->toString(),
        'role' => OrganizationRole::Owner->value,
    ]);
    $this->package = Package::factory()->create([
        'organization_uuid' => $this->organization->uuid,
    ]);
});

describe('package download stats', function () {
    it('returns download stats on package show page', function () {
        $response = $this->actingAs($this->user)
            ->get("/organizations/{$this->organization->slug}/packages/{$this->package->uuid}");

        $response->assertSuccessful();
        $response->assertInertia(fn ($page) => $page
            ->component('organizations/packages/show')
            ->has('downloadStats')
            ->has('downloadStats.totalDownloads')
            ->has('downloadStats.dailyDownloads')
            ->missing('versionDailyDownloads')
        );
    });

    it('skips download and view queries when reloading versions', function () {
        DB::enableQueryLog();
        $this->actingAs($this->user)->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request()) ?? '',
            'X-Inertia-Partial-Component' => 'organizations/packages/show',
            'X-Inertia-Partial-Data' => 'versions,filters',
        ])->get("/organizations/{$this->organization->slug}/packages/{$this->package->uuid}")
            ->assertOk()->assertJsonMissingPath('props.downloadStats')->assertJsonStructure(['props' => ['versions', 'filters']]);

        $sql = implode(' ', array_column(DB::getQueryLog(), 'query'));
        expect($sql)->not->toContain('package_downloads')->not->toContain('package_views');
    });

    it('counts total downloads correctly', function () {
        PackageDownload::factory()
            ->count(7)
            ->forOrganization($this->organization)
            ->forPackage($this->package)
            ->create();

        $response = $this->actingAs($this->user)
            ->get("/organizations/{$this->organization->slug}/packages/{$this->package->uuid}");

        $response->assertInertia(fn ($page) => $page
            ->where('downloadStats.totalDownloads', 7)
        );
    });

    it('groups downloads by version in daily data', function () {
        PackageDownload::factory()
            ->count(5)
            ->forOrganization($this->organization)
            ->forPackage($this->package)
            ->create(['version' => '1.0.0']);

        PackageDownload::factory()
            ->count(3)
            ->forOrganization($this->organization)
            ->forPackage($this->package)
            ->create(['version' => '2.0.0']);

        $response = $this->actingAs($this->user)
            ->get("/organizations/{$this->organization->slug}/packages/{$this->package->uuid}");

        $response->assertInertia(fn ($page) => $page
            ->missing('versionDailyDownloads')
            ->reloadOnly('versionDailyDownloads', fn ($reload) => $reload
                ->missing('versions')
                ->missing('downloadStats')
                ->has('versionDailyDownloads', 2)
                ->where('versionDailyDownloads.0.version', '1.0.0')
                ->where('versionDailyDownloads.1.version', '2.0.0')
            )
        );
    });

    it('returns 30 days of daily download data', function () {
        $response = $this->actingAs($this->user)
            ->get("/organizations/{$this->organization->slug}/packages/{$this->package->uuid}");

        $response->assertInertia(fn ($page) => $page
            ->has('downloadStats.dailyDownloads', 30)
        );
    });

    it('returns empty stats for package with no downloads', function () {
        $response = $this->actingAs($this->user)
            ->get("/organizations/{$this->organization->slug}/packages/{$this->package->uuid}");

        $response->assertInertia(fn ($page) => $page
            ->where('downloadStats.totalDownloads', 0)
            ->has('downloadStats.dailyDownloads', 30)
            ->reloadOnly('versionDailyDownloads', fn ($reload) => $reload->has('versionDailyDownloads', 0))
        );
    });

    it('does not count downloads from other packages', function () {
        $otherPackage = Package::factory()->create([
            'organization_uuid' => $this->organization->uuid,
        ]);

        PackageDownload::factory()
            ->count(5)
            ->forOrganization($this->organization)
            ->forPackage($otherPackage)
            ->create();

        PackageDownload::factory()
            ->count(2)
            ->forOrganization($this->organization)
            ->forPackage($this->package)
            ->create();

        $response = $this->actingAs($this->user)
            ->get("/organizations/{$this->organization->slug}/packages/{$this->package->uuid}");

        $response->assertInertia(fn ($page) => $page
            ->where('downloadStats.totalDownloads', 2)
        );
    });
});

describe('organization download stats', function () {
    it('returns total downloads in organization stats', function () {
        PackageDownload::factory()
            ->count(10)
            ->forOrganization($this->organization)
            ->forPackage($this->package)
            ->create();

        $response = $this->actingAs($this->user)
            ->get("/organizations/{$this->organization->slug}");

        $response->assertInertia(fn ($page) => $page
            ->where('stats.totalDownloads', 10)
            ->has('stats.dailyDownloads', 30)
        );
    });

    it('returns zero downloads for organization with no downloads', function () {
        $response = $this->actingAs($this->user)
            ->get("/organizations/{$this->organization->slug}");

        $response->assertInertia(fn ($page) => $page
            ->where('stats.totalDownloads', 0)
            ->has('stats.dailyDownloads', 30)
        );
    });
});
