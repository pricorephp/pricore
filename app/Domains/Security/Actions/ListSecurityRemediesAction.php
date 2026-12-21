<?php

namespace App\Domains\Security\Actions;

use App\Domains\Security\Contracts\Data\RemedyAdvisoryData;
use App\Domains\Security\Contracts\Data\SecurityRemedyData;
use App\Domains\Security\Contracts\Enums\AdvisoryExposure;
use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use App\Models\Organization;
use App\Models\PackageVersion;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

class ListSecurityRemediesAction
{
    public function __construct(
        protected BuildRelevantMatchesQueryAction $buildRelevantMatchesQueryAction,
    ) {}

    /**
     * The changes that resolve the findings that need action, the most severe
     * first. One change usually resolves several advisories.
     *
     * @param  Builder<PackageVersion>  $relevantVersionUuids  As built by CollectRelevantVersionUuidsAction
     * @param  (Closure(QueryBuilder): mixed)|null  $constrain  Narrows the matches down
     * @return Collection<string, array<int, SecurityRemedyData>> By package UUID
     */
    public function handle(Organization $organization, Builder $relevantVersionUuids, ?Closure $constrain = null): Collection
    {
        return $this->buildRelevantMatchesQueryAction->handle($organization, $relevantVersionUuids)
            ->where('security_advisory_matches.exposure', AdvisoryExposure::Affected->value)
            ->tap($constrain ?? fn (QueryBuilder $query) => $query)
            ->orderBy('package_versions.version')
            ->get([
                'packages.uuid as package_uuid',
                'packages.name as package_name',
                'packages.mirror_uuid',
                'package_versions.version',
                'security_advisories.uuid as advisory_uuid',
                'security_advisories.title',
                'security_advisories.cve',
                'security_advisories.severity',
                'security_advisory_matches.dependency_name',
                'security_advisory_matches.fixed_in',
            ])
            ->groupBy('package_uuid')
            ->map(fn (Collection $matches) => $matches
                ->groupBy(fn (object $match) => strtolower($match->dependency_name ?? '').'|'.$match->fixed_in)
                ->map($this->remedy(...))
                ->sortByDesc(fn (SecurityRemedyData $remedy) => $remedy->highestSeverity->weight())
                ->values()
                ->all());
    }

    /**
     * @param  Collection<int, \stdClass>  $matches
     */
    protected function remedy(Collection $matches): SecurityRemedyData
    {
        $match = $matches->firstOrFail();
        $advisories = $matches
            ->unique('advisory_uuid')
            ->map(fn (object $match) => new RemedyAdvisoryData(
                uuid: $match->advisory_uuid,
                title: $match->title,
                cve: $match->cve,
                severity: AdvisorySeverity::from($match->severity),
            ))
            ->sortByDesc(fn (RemedyAdvisoryData $advisory) => $advisory->severity->weight())
            ->values();

        return new SecurityRemedyData(
            packageName: $match->package_name,
            dependencyName: $match->dependency_name,
            fixedIn: $match->fixed_in,
            summary: $this->summary($match->dependency_name, $match->fixed_in, $match->mirror_uuid !== null),
            highestSeverity: $advisories->firstOrFail()->severity,
            advisories: $advisories->all(),
            versions: $matches->pluck('version')->unique()->values()->all(),
        );
    }

    protected function summary(?string $dependencyName, ?string $fixedIn, bool $isMirrored): string
    {
        return match (true) {
            $dependencyName === null && $fixedIn === null => 'The package itself is vulnerable, and no fixed version is known.',
            $dependencyName === null => "The package itself is vulnerable. Fixed in {$fixedIn}.",
            $fixedIn === null => "Replace {$dependencyName}: no fixed version is known.",
            // Only the maintainers of a mirrored package can change what it requires.
            $isMirrored => "Requires a vulnerable version of {$dependencyName}, fixed in {$fixedIn}. Check for a newer release or an alternative.",
            default => "Raise {$dependencyName} to a fixed version, such as {$fixedIn}.",
        };
    }
}
