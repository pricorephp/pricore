<?php

namespace App\Domains\Security\Actions;

use App\Domains\Security\Contracts\Data\SecurityStatsData;
use App\Models\Organization;
use App\Models\PackageVersion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class BuildSecurityStatsAction
{
    public function __construct(
        protected BuildFindingsQueryAction $buildFindingsQueryAction,
    ) {}

    /**
     * @param  Builder<PackageVersion>  $relevantVersionUuids  As built by CollectRelevantVersionUuidsAction
     */
    public function handle(Organization $organization, Builder $relevantVersionUuids): SecurityStatsData
    {
        $stats = DB::query()
            ->fromSub($this->buildFindingsQueryAction->handle($organization, $relevantVersionUuids), 'findings')
            ->select([
                DB::raw('COUNT(DISTINCT CASE WHEN is_affected = 1 THEN package_uuid END) as affected_packages'),
                DB::raw('COALESCE(SUM(is_affected), 0) as total_vulnerabilities'),
                DB::raw("SUM(CASE WHEN severity = 'critical' THEN is_affected ELSE 0 END) as critical_count"),
                DB::raw("SUM(CASE WHEN severity = 'high' THEN is_affected ELSE 0 END) as high_count"),
                DB::raw("SUM(CASE WHEN severity = 'medium' THEN is_affected ELSE 0 END) as medium_count"),
                DB::raw("SUM(CASE WHEN severity = 'low' THEN is_affected ELSE 0 END) as low_count"),
                DB::raw("SUM(CASE WHEN severity = 'unknown' THEN is_affected ELSE 0 END) as unknown_count"),
                DB::raw('SUM(1 - is_affected) as other_count'),
            ])
            ->first();

        return new SecurityStatsData(
            affectedPackages: (int) ($stats->affected_packages ?? 0),
            totalVulnerabilities: (int) ($stats->total_vulnerabilities ?? 0),
            criticalCount: (int) ($stats->critical_count ?? 0),
            highCount: (int) ($stats->high_count ?? 0),
            mediumCount: (int) ($stats->medium_count ?? 0),
            lowCount: (int) ($stats->low_count ?? 0),
            unknownCount: (int) ($stats->unknown_count ?? 0),
            otherCount: (int) ($stats->other_count ?? 0),
        );
    }
}
