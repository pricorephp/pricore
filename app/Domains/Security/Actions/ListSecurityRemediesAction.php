<?php

namespace App\Domains\Security\Actions;

use App\Domains\Security\Contracts\Data\SecurityRemedyData;
use App\Domains\Security\Contracts\Enums\AdvisoryExposure;
use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use App\Models\Organization;
use App\Models\PackageVersion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ListSecurityRemediesAction
{
    /**
     * The changes that resolve the findings that need action, the most severe
     * first. One change usually resolves several advisories.
     *
     * @param  Builder<PackageVersion>  $relevantVersionUuids  As built by CollectRelevantVersionUuidsAction
     * @return Collection<string, array<int, SecurityRemedyData>> By package UUID
     */
    public function handle(Organization $organization, Builder $relevantVersionUuids, ?AdvisorySeverity $severity = null): Collection
    {
        return DB::table('security_advisory_matches')
            ->joinSub($relevantVersionUuids, 'relevant_versions', 'relevant_versions.uuid', '=', 'security_advisory_matches.package_version_uuid')
            ->join('package_versions', 'security_advisory_matches.package_version_uuid', '=', 'package_versions.uuid')
            ->join('packages', 'package_versions.package_uuid', '=', 'packages.uuid')
            ->join('security_advisories', 'security_advisory_matches.security_advisory_uuid', '=', 'security_advisories.uuid')
            ->where('packages.organization_uuid', $organization->uuid)
            ->where('security_advisory_matches.exposure', AdvisoryExposure::Affected->value)
            ->when($severity?->value, fn ($query, string $severity) => $query->where('security_advisories.severity', $severity))
            ->orderBy('package_versions.version')
            ->get([
                'packages.uuid as package_uuid',
                'package_versions.version',
                'security_advisories.uuid as advisory_uuid',
                'security_advisories.severity',
                'security_advisory_matches.dependency_name',
                'security_advisory_matches.fixed_in',
            ])
            ->groupBy('package_uuid')
            ->map(fn (Collection $matches) => $matches
                ->groupBy(fn (object $match) => strtolower($match->dependency_name ?? '').'|'.$match->fixed_in)
                ->map(fn (Collection $matches) => new SecurityRemedyData(
                    dependencyName: $matches->firstOrFail()->dependency_name,
                    fixedIn: $matches->firstOrFail()->fixed_in,
                    advisoryCount: $matches->unique('advisory_uuid')->count(),
                    highestSeverity: AdvisorySeverity::fromWeight(
                        (int) $matches->max(fn (object $match) => AdvisorySeverity::from($match->severity)->weight()),
                    ),
                    versions: $matches->pluck('version')->unique()->values()->all(),
                ))
                ->sortByDesc(fn (SecurityRemedyData $remedy) => $remedy->highestSeverity->weight())
                ->values()
                ->all());
    }
}
