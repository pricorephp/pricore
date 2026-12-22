<?php

namespace App\Domains\Project\Actions;

use App\Domains\Project\Contracts\Data\MatchedPackageData;
use App\Domains\Project\Contracts\Data\ProjectData;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectPackage;
use App\Models\User;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Illuminate\Support\Collection;
use UnexpectedValueException;

class ListProjectsAction
{
    private const int MATCHES_SHOWN = 3;

    public function __construct(
        protected ListHiddenPackageNamesAction $listHiddenPackageNamesAction,
        protected CountProjectProblemsAction $countProjectProblemsAction,
    ) {}

    /**
     * Search on a part of the name of the project or of a package it has
     * installed, or on a package with a version such as "monolog/monolog <3.0".
     *
     * @return array<int, ProjectData>
     *
     * @throws UnexpectedValueException when the version constraint can't be read
     */
    public function handle(Organization $organization, ?User $user, string $search = ''): array
    {
        $hiddenPackageNames = $this->listHiddenPackageNamesAction->handle($user, $organization);
        [$term, $constraint] = $this->parse($search);

        $matches = $term === '' ? collect() : $this->matchingPackages($organization, $term, $constraint, $hiddenPackageNames);

        $projects = $organization->projects()
            ->with('repository')
            ->orderBy('name')
            ->get()
            ->filter(fn (Project $project) => $term === ''
                || $matches->has($project->uuid)
                || ($constraint === null && str_contains(strtolower($project->name), $term)));

        $counts = $organization->security_audits_enabled
            ? $this->countProjectProblemsAction->handle($projects->pluck('uuid')->all(), $hiddenPackageNames)
            : [];

        return $projects
            ->map(function (Project $project) use ($counts, $matches) {
                $projectMatches = $matches->get($project->uuid, collect());

                return ProjectData::fromModel(
                    $project,
                    $counts[$project->uuid] ?? null,
                    $projectMatches->take(self::MATCHES_SHOWN)->map(fn (ProjectPackage $package) => new MatchedPackageData($package->name, $package->version))->values()->all(),
                    $projectMatches->count(),
                );
            })
            ->values()
            ->all();
    }

    /**
     * Composer accepts "vendor/package:1.0" and "vendor/package 1.0", so both
     * can be pasted here.
     *
     * @return array{string, string|null}
     */
    private function parse(string $search): array
    {
        $search = strtolower(trim($search));

        if (! preg_match('#^([a-z0-9_.-]+/[a-z0-9_.-]+)\s*(?:[:=@\s]\s*|(?=[<>^~!]))(\S.*)$#', $search, $parts)) {
            return [$search, null];
        }

        (new VersionParser)->parseConstraints($parts[2]);

        return [$parts[1], $parts[2]];
    }

    /**
     * @param  array<int, string>  $hiddenPackageNames
     * @return Collection<string, Collection<int, ProjectPackage>> By project
     */
    private function matchingPackages(Organization $organization, string $term, ?string $constraint, array $hiddenPackageNames): Collection
    {
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';

        return ProjectPackage::query()
            ->whereIn('project_uuid', $organization->projects()->select('uuid'))
            ->whereNotIn('name', $hiddenPackageNames)
            ->when(
                $constraint === null,
                fn ($query) => $query->whereRaw("name like ? escape '!'", [$pattern]),
                fn ($query) => $query->where('name', $term),
            )
            // A package with exactly this name comes first, such as laravel/framework
            // before laravel/framework-tools.
            ->orderByRaw('case when name = ? then 0 else 1 end', [$term])
            ->orderBy('name')
            ->get(['project_uuid', 'name', 'version', 'normalized_version'])
            ->filter(fn (ProjectPackage $package) => $constraint === null || $this->satisfies($package->normalized_version, $constraint))
            ->toBase()
            ->groupBy('project_uuid');
    }

    private function satisfies(string $version, string $constraint): bool
    {
        try {
            return Semver::satisfies($version, $constraint);
        } catch (UnexpectedValueException) {
            return false;
        }
    }
}
