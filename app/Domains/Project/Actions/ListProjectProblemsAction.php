<?php

namespace App\Domains\Project\Actions;

use App\Domains\Project\Contracts\Data\MatchedPackageData;
use App\Domains\Project\Contracts\Data\PackageBlockerData;
use App\Domains\Project\Contracts\Data\ProjectAdvisoryData;
use App\Domains\Project\Contracts\Data\ProjectProblemData;
use App\Domains\Project\Contracts\Data\ProjectProblemsData;
use App\Domains\Project\Contracts\Enums\PackageResolution;
use App\Models\MalwareListing;
use App\Models\Project;
use App\Models\ProjectPackage;
use App\Models\SecurityAdvisory;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class ListProjectProblemsAction
{
    public function __construct(
        protected ListHiddenPackageNamesAction $listHiddenPackageNamesAction,
    ) {}

    public function handle(Project $project, ?User $user): ProjectProblemsData
    {
        $hiddenPackageNames = $this->listHiddenPackageNamesAction->handle($user, $project->organization);

        $packages = $project->packages()
            ->whereNotIn('name', $hiddenPackageNames)
            ->where(fn (Builder $query) => $query->where('is_malware', true)->orWhereNotNull('resolution'))
            ->with('advisories')
            ->orderBy('name')
            ->get();

        $malwareUrls = MalwareListing::query()
            ->whereIn('package_name', $packages->where('is_malware', true)->pluck('name'))
            ->get()
            ->mapWithKeys(fn (MalwareListing $listing) => [$listing->package_name => $listing->url()])
            ->all();

        $ownPackageUuids = $project->organization->packages()
            ->whereNull('mirror_uuid')
            ->pluck('uuid', 'name')
            ->mapWithKeys(fn (string $uuid, string $name) => [strtolower($name) => $uuid])
            ->all();

        [$problems, $uncheckable] = $packages->partition(fn (ProjectPackage $package) => $package->is_malware || $package->advisories->isNotEmpty());

        $problems = $problems
            ->map(fn (ProjectPackage $package) => $this->problem($package, $hiddenPackageNames, $ownPackageUuids, $malwareUrls))
            ->sortBy([
                fn (ProjectProblemData $a, ProjectProblemData $b) => ($b->malwareUrl !== null) <=> ($a->malwareUrl !== null),
                fn (ProjectProblemData $a, ProjectProblemData $b) => ($b->severity?->weight() ?? 0) <=> ($a->severity?->weight() ?? 0),
                fn (ProjectProblemData $a, ProjectProblemData $b) => $a->name <=> $b->name,
            ])
            ->values();

        $updatable = $problems->whereNull('malwareUrl')->where('resolution', PackageResolution::Update)->pluck('name')->sort();

        return new ProjectProblemsData(
            problems: $problems->all(),
            updateAllCommand: $updatable->count() > 1 ? "composer update {$updatable->implode(' ')} -W" : null,
            uncheckable: $uncheckable->map(fn (ProjectPackage $package) => new MatchedPackageData($package->name, $package->version))->values()->all(),
        );
    }

    /**
     * @param  array<int, string>  $hiddenPackageNames
     * @param  array<string, string>  $ownPackageUuids
     * @param  array<string, string>  $malwareUrls
     */
    private function problem(ProjectPackage $package, array $hiddenPackageNames, array $ownPackageUuids, array $malwareUrls): ProjectProblemData
    {
        $blockers = collect($package->blockers);
        $projectBlocker = $blockers->firstWhere('name', ResolveVulnerablePackageAction::ROOT);
        $fixedIn = $package->fixed_in === null ? null : ltrim($package->fixed_in, 'vV');

        return new ProjectProblemData(
            uuid: $package->uuid,
            name: $package->name,
            version: $package->version,
            isDev: $package->is_dev,
            dependencyPath: array_map(fn (string $name) => in_array($name, $hiddenPackageNames, true) ? null : $name, $package->dependency_path),
            severity: $package->advisories->sortByDesc(fn (SecurityAdvisory $advisory) => $advisory->severity->weight())->first()?->severity,
            advisories: $package->advisories
                ->sortByDesc(fn (SecurityAdvisory $advisory) => $advisory->severity->weight())
                ->map(fn (SecurityAdvisory $advisory) => ProjectAdvisoryData::fromModel($advisory))
                ->values()
                ->all(),
            malwareUrl: $package->is_malware ? ($malwareUrls[$package->name] ?? "https://packagist.org/packages/{$package->name}") : null,
            resolution: $package->resolution,
            fixedIn: $fixedIn,
            isMajorUpdate: $fixedIn !== null && (int) $fixedIn > (int) $package->normalized_version,
            projectConstraint: $projectBlocker['constraint'] ?? null,
            blockers: $blockers
                ->where('name', '!=', ResolveVulnerablePackageAction::ROOT)
                ->map(fn (array $blocker) => new PackageBlockerData(
                    name: in_array($blocker['name'], $hiddenPackageNames, true) ? null : $blocker['name'],
                    constraint: $blocker['constraint'],
                    as: $blocker['as'] ?? null,
                    ownPackageUuid: in_array($blocker['name'], $hiddenPackageNames, true) ? null : ($ownPackageUuids[$blocker['name']] ?? null),
                ))
                ->sortBy(fn (PackageBlockerData $blocker) => $blocker->ownPackageUuid === null)
                ->values()
                ->all(),
            abandoned: $package->abandoned,
            command: $this->command($package, $fixedIn),
        );
    }

    /**
     * -W lets Composer update the dependencies of the package as well, which a
     * fixed version often needs.
     */
    private function command(ProjectPackage $package, ?string $fixedIn): ?string
    {
        // An update could bring in another malicious version.
        if ($package->is_malware) {
            return null;
        }

        return match ($package->resolution) {
            PackageResolution::Update => "composer update {$package->name} -W",
            PackageResolution::RaiseConstraint => "composer require {$package->name}:^{$fixedIn}".($package->is_root_dev ? ' --dev' : '').' -W',
            PackageResolution::Blocked => "composer why-not {$package->name} {$fixedIn}",
            default => null,
        };
    }
}
