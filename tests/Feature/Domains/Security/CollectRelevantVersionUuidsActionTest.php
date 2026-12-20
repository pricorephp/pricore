<?php

use App\Domains\Security\Actions\CollectRelevantVersionUuidsAction;
use App\Models\Mirror;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;

it('collects the latest stable version of each package and the dev versions of its own packages', function () {
    $organization = Organization::factory()->create();
    $billing = Package::factory()->forOrganization($organization)->create();
    $tools = Package::factory()->forOrganization($organization)->create();
    $mirrored = Package::factory()->withoutRepository()->forOrganization($organization)
        ->create(['mirror_uuid' => Mirror::factory()->forOrganization($organization)->create()->uuid]);
    $other = Package::factory()->forOrganization(Organization::factory()->create())->create();

    $version = fn (Package $package, string $version, string $normalized) => PackageVersion::factory()
        ->forPackage($package)
        ->create(['version' => $version, 'normalized_version' => $normalized]);

    $version($billing, '9.0.0', '9.0.0.0');
    $billingLatest = $version($billing, '10.0.0', '10.0.0.0');
    $billingDev = $version($billing, 'dev-main', 'dev-main');
    $toolsLatest = $version($tools, '1.2.0', '1.2.0.0');
    $version($tools, '1.1.9', '1.1.9.0');
    $mirroredLatest = $version($mirrored, '7.4.0', '7.4.0.0');
    $version($mirrored, '7.3.0', '7.3.0.0');
    $version($mirrored, '5.4.x-dev', '5.4.9999999.9999999-dev');
    $version($mirrored, 'dev-main', 'dev-main');
    $version($other, '1.0.0', '1.0.0.0');
    $version($other, 'dev-main', 'dev-main');

    $uuids = app(CollectRelevantVersionUuidsAction::class)->handle($organization)->pluck('uuid')->all();

    expect($uuids)->toEqualCanonicalizing([$billingLatest->uuid, $billingDev->uuid, $toolsLatest->uuid, $mirroredLatest->uuid]);
});
