<?php

namespace App\Domains\Project\Actions;

use App\Domains\Project\Contracts\Data\ProjectProblemCountsData;
use App\Domains\Project\Contracts\Enums\PackageResolution;
use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use App\Models\ProjectPackage;
use Illuminate\Database\Eloquent\Builder;

class CountProjectProblemsAction
{
    /**
     * @param  array<int, string>  $projectUuids
     * @param  array<int, string>  $hiddenPackageNames
     * @return array<string, ProjectProblemCountsData> By project
     */
    public function handle(array $projectUuids, array $hiddenPackageNames): array
    {
        $packages = ProjectPackage::query()
            ->leftJoin('project_package_advisories', 'project_package_advisories.project_package_uuid', '=', 'project_packages.uuid')
            ->leftJoin('security_advisories', 'security_advisories.uuid', '=', 'project_package_advisories.security_advisory_uuid')
            ->whereIn('project_packages.project_uuid', $projectUuids)
            ->whereNotIn('project_packages.name', $hiddenPackageNames)
            ->where(fn (Builder $query) => $query->where('project_packages.is_malware', true)->orWhereNotNull('security_advisories.uuid'))
            ->distinct()
            ->toBase()
            ->get(['project_packages.uuid', 'project_packages.project_uuid', 'project_packages.is_malware', 'project_packages.resolution', 'security_advisories.severity'])
            ->groupBy('uuid');

        $counts = [];
        foreach ($projectUuids as $projectUuid) {
            $counts[$projectUuid] = new ProjectProblemCountsData;
        }

        foreach ($packages as $rows) {
            $package = $rows->firstOrFail();
            $projectProblemCountsData = $counts[$package->project_uuid];
            $projectProblemCountsData->total++;

            if ($package->is_malware) {
                $projectProblemCountsData->malware++;
            } elseif ($package->resolution === PackageResolution::Update->value) {
                $projectProblemCountsData->updatable++;
            }

            $severities = $rows->pluck('severity')->filter()->map(AdvisorySeverity::from(...));

            if ($severities->isNotEmpty()) {
                $worst = AdvisorySeverity::fromWeight((int) $severities->max(fn (AdvisorySeverity $severity) => $severity->weight()));
                $projectProblemCountsData->{$worst->value}++;
            }
        }

        return $counts;
    }
}
