<?php

namespace App\Domains\Package\Actions;

use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\Package;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HasHiddenPackagesAction
{
    public function __construct(
        protected PackageAccessResolverInterface $packageAccessResolver,
    ) {}

    /**
     * Whether any of the given packages is hidden from the actor, so that a
     * removal sweeping them all along must be refused.
     *
     * @param  HasMany<Package, *>  $packages
     */
    public function handle(User|AccessToken|null $actor, Organization $organization, HasMany $packages): bool
    {
        return $packages->getQuery()->clone()
            ->whereNotIn('packages.uuid', $this->packageAccessResolver
                ->visiblePackagesQuery($actor, $organization)
                ->select('packages.uuid'))
            ->exists();
    }
}
