<?php

namespace App\Domains\Package\Services;

use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\Package;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Everyone who may access an organization sees all of its packages.
 */
class OrganizationPackageAccessResolver implements PackageAccessResolverInterface
{
    public function visiblePackagesQuery(User|AccessToken|null $actor, Organization $organization): Builder
    {
        return Package::query()->where('packages.organization_uuid', $organization->uuid);
    }

    public function canAccess(User|AccessToken|null $actor, Package $package): bool
    {
        return true;
    }
}
