<?php

use App\Domains\Package\Contracts\Data\FrequentPackageData;
use App\Domains\Package\Contracts\Data\PackageData;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use Illuminate\Support\Facades\DB;

it('projects semantic stable versions without extra reads for packages with no release', function () {
    $organization = Organization::factory()->create();
    $packages = Package::factory()->forOrganization($organization)->withoutRepository()->count(50)->create();
    foreach (['9.0.0', '10.0.0'] as $version) {
        PackageVersion::factory()->forPackage($packages[0])->create(['version' => $version, 'normalized_version' => $version.'.0']);
    }
    foreach ([$packages[0], $packages[1]] as $package) {
        PackageVersion::factory()->forPackage($package)->create(['version' => 'dev-main', 'normalized_version' => 'dev-main']);
    }

    DB::enableQueryLog();
    $results = $organization->packages()->with(['repository', 'mirror'])->withCount('versions')
        ->withLatestStableVersion()->get()->keyBy('uuid');

    $list = $results->map(fn (Package $package) => PackageData::fromModel($package));
    $frequent = $results->map(fn (Package $package) => FrequentPackageData::fromModel($package));
    expect($list)->toHaveCount(50)
        ->and($list[$packages[0]->uuid]->latestVersion)->toBe('10.0.0')
        ->and($frequent[$packages[0]->uuid]->latestVersion)->toBe('10.0.0')
        ->and($list[$packages[1]->uuid]->latestVersion)->toBeNull()
        ->and($frequent[$packages[2]->uuid]->latestVersion)->toBeNull()
        ->and(DB::getQueryLog())->toHaveCount(1);

    expect($packages[0]->latestStableVersionName())->toBe('10.0.0');
});
