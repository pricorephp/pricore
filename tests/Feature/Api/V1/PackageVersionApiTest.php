<?php

use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\SecurityAdvisory;
use App\Models\SecurityAdvisoryMatch;
use App\Models\User;

it('reports the vulnerabilities of each version', function () {
    $user = User::factory()->create();
    $organization = Organization::factory()->create(['owner_uuid' => $user->uuid]);
    joinOrganization($organization, $user, OrganizationRole::Owner);
    $package = Package::factory()->forOrganization($organization)->create();

    $vulnerable = PackageVersion::factory()->forPackage($package)->create(['version' => '2.0.0', 'normalized_version' => '2.0.0.0']);
    PackageVersion::factory()->forPackage($package)->create(['version' => '1.0.0', 'normalized_version' => '1.0.0.0']);

    foreach ([AdvisorySeverity::Low, AdvisorySeverity::High] as $severity) {
        SecurityAdvisoryMatch::factory()->create([
            'security_advisory_uuid' => SecurityAdvisory::factory()->create(['severity' => $severity])->uuid,
            'package_version_uuid' => $vulnerable->uuid,
        ]);
    }

    $this->withToken(personalAccessToken($user))
        ->getJson("/api/v1/organizations/{$organization->slug}/packages/{$package->uuid}/versions")
        ->assertOk()
        ->assertJsonPath('data.*.vulnerabilityCount', [2, 0])
        ->assertJsonPath('data.*.highestSeverity', ['high', null])
        ->assertJsonPath('data.*.affectedCount', [2, 0]);
});
