<?php

namespace App\Domains\Project\Actions;

use App\Domains\Project\Contracts\Data\PackageUsageData;
use App\Models\Organization;
use App\Models\Package;
use App\Models\ProjectPackage;
use App\Models\User;

class ListPackageUsagesAction
{
    public function __construct(
        protected ListHiddenPackageNamesAction $listHiddenPackageNamesAction,
        protected IsVersionBehindAction $isVersionBehindAction,
    ) {}

    /**
     * The projects that have the package installed, by name.
     *
     * @return array<int, PackageUsageData>
     */
    public function handle(Organization $organization, Package $package, ?User $user): array
    {
        $usages = ProjectPackage::query()
            ->where('name', strtolower($package->name))
            ->whereIn('project_uuid', $organization->projects()->select('uuid'))
            ->with('project:uuid,name')
            ->get();

        if ($usages->isEmpty()) {
            return [];
        }

        $hiddenPackageNames = $this->listHiddenPackageNamesAction->handle($user, $organization);
        $latestVersion = $package->latestStableVersionName();

        return $usages
            ->map(function (ProjectPackage $projectPackage) use ($hiddenPackageNames, $latestVersion) {
                $via = $projectPackage->dependency_path[0] ?? null;

                return new PackageUsageData(
                    projectUuid: $projectPackage->project_uuid,
                    projectName: $projectPackage->project->name,
                    version: $projectPackage->version,
                    normalizedVersion: $projectPackage->normalized_version,
                    isDev: $projectPackage->is_dev,
                    constraint: $projectPackage->root_constraint,
                    via: in_array($via, $hiddenPackageNames, true) ? null : $via,
                    isBehind: $this->isVersionBehindAction->handle($projectPackage->normalized_version, $latestVersion),
                );
            })
            ->sortBy('projectName', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }
}
