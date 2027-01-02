<?php

namespace App\Domains\Project\Actions;

use App\Domains\Project\Contracts\Data\ProjectPackageData;
use App\Models\Package;
use App\Models\Project;
use App\Models\ProjectPackage;
use App\Models\User;

class ListProjectPackagesAction
{
    public function __construct(
        protected ListHiddenPackageNamesAction $listHiddenPackageNamesAction,
        protected IsVersionBehindAction $isVersionBehindAction,
    ) {}

    /**
     * Everything the project has installed, the organization's own packages first.
     *
     * @return array<int, ProjectPackageData>
     */
    public function handle(Project $project, ?User $user): array
    {
        $hiddenPackageNames = $this->listHiddenPackageNamesAction->handle($user, $project->organization);

        // What was found earlier stays stored while scanning is turned off.
        $isScanned = $project->organization->security_audits_enabled;

        $installed = $project->packages()->whereNotIn('name', $hiddenPackageNames)->withExists('advisories')->orderBy('name')->get();

        $known = $project->organization->packages()
            ->withLatestStableVersion()
            ->get()
            ->sortBy(fn (Package $package) => $package->mirror_uuid === null)
            ->keyBy(fn (Package $package) => strtolower($package->name));

        return $installed
            ->map(function (ProjectPackage $projectPackage) use ($known, $hiddenPackageNames, $isScanned) {
                $package = $known->get($projectPackage->name);
                $isOwn = $package !== null && $package->mirror_uuid === null;
                $latestVersion = $isOwn ? $package->latestStableVersionName() : null;

                return new ProjectPackageData(
                    name: $projectPackage->name,
                    version: $projectPackage->version,
                    isDev: $projectPackage->is_dev,
                    constraint: $projectPackage->root_constraint,
                    dependencyPath: array_map(fn (string $name) => in_array($name, $hiddenPackageNames, true) ? null : $name, $projectPackage->dependency_path),
                    hasProblem: $isScanned && ($projectPackage->is_malware || $projectPackage->getAttribute('advisories_exists')),
                    packageUuid: $package?->uuid,
                    isOwn: $isOwn,
                    latestVersion: $latestVersion,
                    isBehind: $this->isVersionBehindAction->handle($projectPackage->normalized_version, $latestVersion),
                );
            })
            ->sortBy(fn (ProjectPackageData $package) => ! $package->isOwn)
            ->values()
            ->all();
    }
}
