<?php

namespace App\Domains\Project\Actions;

use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Models\Organization;
use App\Models\User;

class ListHiddenPackageNamesAction
{
    public function __construct(
        protected PackageAccessResolverInterface $packageAccessResolver,
    ) {}

    /**
     * Lock files name every package a project uses, including those of the
     * organization that the user may not know about.
     *
     * @return array<int, string> In lowercase
     */
    public function handle(?User $user, Organization $organization): array
    {
        return $organization->packages()
            ->whereNotIn('uuid', $this->packageAccessResolver->visiblePackagesQuery($user, $organization)->select('packages.uuid'))
            ->pluck('name')
            ->map(strtolower(...))
            ->unique()
            ->values()
            ->all();
    }
}
