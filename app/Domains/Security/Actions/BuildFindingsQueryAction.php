<?php

namespace App\Domains\Security\Actions;

use App\Domains\Security\Contracts\Enums\AdvisoryExposure;
use App\Models\Organization;
use App\Models\PackageVersion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class BuildFindingsQueryAction
{
    /**
     * One row per package, advisory and dependency. Several branches of a
     * package usually share a problem, which counts once and needs action
     * (is_affected) when it does in any of them.
     *
     * @param  Builder<PackageVersion>  $relevantVersionUuids  As built by CollectRelevantVersionUuidsAction
     */
    public function handle(Organization $organization, Builder $relevantVersionUuids): QueryBuilder
    {
        return DB::table('security_advisory_matches')
            ->joinSub($relevantVersionUuids, 'relevant_versions', 'relevant_versions.uuid', '=', 'security_advisory_matches.package_version_uuid')
            ->join('package_versions', 'security_advisory_matches.package_version_uuid', '=', 'package_versions.uuid')
            ->join('packages', 'package_versions.package_uuid', '=', 'packages.uuid')
            ->join('security_advisories', 'security_advisory_matches.security_advisory_uuid', '=', 'security_advisories.uuid')
            ->where('packages.organization_uuid', $organization->uuid)
            ->select(['packages.uuid as package_uuid', 'security_advisories.severity'])
            ->selectRaw('MAX(CASE WHEN security_advisory_matches.exposure = ? THEN 1 ELSE 0 END) as is_affected', [AdvisoryExposure::Affected->value])
            ->groupBy('packages.uuid', 'security_advisories.uuid', 'security_advisories.severity')
            ->groupByRaw('LOWER(security_advisory_matches.dependency_name)');
    }
}
