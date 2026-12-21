<?php

namespace App\Domains\Security\Actions;

use App\Models\Organization;
use App\Models\PackageVersion;
use App\Models\SecurityDismissal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class BuildRelevantMatchesQueryAction
{
    /**
     * The advisory matches of an organization that nobody dismissed, joined
     * with their version, package and advisory.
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
            ->whereNotExists(SecurityDismissal::forOuterMatch());
    }
}
