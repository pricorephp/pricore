<?php

namespace App\Domains\Package\Actions;

use App\Domains\Package\Contracts\Data\PackageFacetsData;
use App\Domains\Package\Contracts\Data\PackageSourceOptionData;
use App\Domains\Package\Contracts\Enums\PackageSource;
use App\Domains\Package\Contracts\Enums\PackageStatus;
use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\Package;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class BuildPackageFacetsAction
{
    public function __construct(
        protected FilterPackagesAction $filterPackagesAction,
        protected PackageAccessResolverInterface $packageAccessResolver,
        protected BuildVisiblePackagesConstraintAction $buildVisiblePackagesConstraintAction,
    ) {}

    /**
     * Counts cover the whole organization, not the current filters, so the
     * options stay put while the list narrows.
     */
    public function handle(Organization $organization, User|AccessToken|null $actor): PackageFacetsData
    {
        $sources = [];

        foreach ([PackageSource::Repository, PackageSource::Upload] as $source) {
            $count = $this->filterPackagesAction->applySource($this->query($organization, $actor), $source)->count();

            if ($count > 0) {
                $sources[] = new PackageSourceOptionData($source, null, $source->label(), $count);
            }
        }

        $mirrors = $organization->mirrors()
            ->withCount(['packages' => $this->buildVisiblePackagesConstraintAction->handle($actor, $organization)])
            ->orderBy('name')
            ->get();

        foreach ($mirrors as $mirror) {
            $count = $mirror->packages_count ?? 0;

            if ($count > 0) {
                $sources[] = new PackageSourceOptionData(PackageSource::Mirror, $mirror->uuid, $mirror->name, $count);
            }
        }

        return new PackageFacetsData(
            total: $this->query($organization, $actor)->count(),
            sources: $sources,
            vulnerable: $this->filterPackagesAction->applyStatus($this->query($organization, $actor), PackageStatus::Vulnerable)->count(),
            syncFailed: $this->filterPackagesAction->applyStatus($this->query($organization, $actor), PackageStatus::SyncFailed)->count(),
        );
    }

    /**
     * @return Builder<Package>
     */
    protected function query(Organization $organization, User|AccessToken|null $actor): Builder
    {
        return $this->packageAccessResolver->visiblePackagesQuery($actor, $organization);
    }
}
