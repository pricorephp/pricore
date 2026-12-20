<?php

namespace App\Domains\Package\Actions;

use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\Package;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

class BuildVisiblePackagesConstraintAction
{
    public function __construct(
        protected PackageAccessResolverInterface $packageAccessResolver,
    ) {}

    /**
     * A constraint for package relations of the organization's repositories and
     * mirrors (with, withCount, loadCount) that keeps the packages the actor may see.
     *
     * @return Closure(Builder<Package>|Relation<Package, *, *>): void
     */
    public function handle(User|AccessToken|null $actor, Organization $organization): Closure
    {
        $visiblePackageUuids = $this->packageAccessResolver
            ->visiblePackagesQuery($actor, $organization)
            ->select('packages.uuid');

        return function (Builder|Relation $query) use ($visiblePackageUuids): void {
            $query->whereIn('packages.uuid', $visiblePackageUuids);
        };
    }
}
