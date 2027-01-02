<?php

namespace App\Domains\Project\Actions;

use App\Domains\Project\Contracts\Data\PackageResolutionData;
use App\Domains\Project\Contracts\Enums\PackageResolution;
use App\Models\MalwareListing;
use App\Models\Project;
use App\Models\ProjectPackage;
use App\Models\SecurityAdvisory;
use Composer\Semver\Semver;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

class AssessProjectAction
{
    public function __construct(
        protected ResolveVulnerablePackageAction $resolveVulnerablePackageAction,
    ) {}

    /**
     * Compare the installed versions with the known advisories and malware.
     */
    public function handle(Project $project): void
    {
        if (! $project->organization->security_audits_enabled) {
            return;
        }

        DB::transaction(function () use ($project) {
            // A sync replaces the packages, so wait for one that is running.
            if (Project::query()->whereKey($project->uuid)->lockForUpdate()->doesntExist()) {
                return;
            }

            $packages = $project->packages()->with('advisories:uuid')->get();

            $this->storeResults($packages, SecurityAdvisory::byPackageName($packages->pluck('name')->all()));
            $this->flagMalware($project, $packages);
        }, 3);
    }

    /**
     * @param  Collection<int, ProjectPackage>  $packages
     * @param  array<string, array<int, SecurityAdvisory>>  $advisories
     */
    private function storeResults(Collection $packages, array $advisories): void
    {
        $requirers = $this->requirers($packages);

        foreach ($packages as $package) {
            $known = $advisories[$package->name] ?? [];
            $matches = array_values(array_filter($known, fn (SecurityAdvisory $advisory) => $this->affects($advisory, $package)));

            $resolution = $matches !== [] || ($known !== [] && str_starts_with($package->normalized_version, 'dev-'))
                ? $this->resolveVulnerablePackageAction->handle($package->normalized_version, array_column($known, 'affected_versions'), $requirers[$package->name] ?? [])
                : null;

            $package->update($this->attributes($resolution));

            $uuids = array_column($matches, 'uuid');
            if ($uuids !== [] || $package->advisories->isNotEmpty()) {
                $package->advisories()->sync($uuids);
            }
        }
    }

    /**
     * @return array{resolution: PackageResolution|null, fixed_in: string|null, blockers: array<int, array{name: string, constraint: string, as?: string}>|null}
     */
    private function attributes(?PackageResolutionData $packageResolutionData): array
    {
        return [
            'resolution' => $packageResolutionData?->resolution,
            'fixed_in' => $packageResolutionData?->fixedIn,
            'blockers' => $packageResolutionData?->blockers ?: null,
        ];
    }

    /**
     * @param  Collection<int, ProjectPackage>  $packages
     * @return array<string, array<int, array{name: string, constraint: string, as?: string}>>
     */
    private function requirers(Collection $packages): array
    {
        $requirers = [];
        foreach ($packages as $package) {
            if ($package->root_constraint !== null) {
                $requirers[$package->name][] = ['name' => ResolveVulnerablePackageAction::ROOT, 'constraint' => $package->root_constraint];
            }

            foreach ($package->requirements as $requirement) {
                $requirers[$requirement['name']][] = [...$requirement, 'name' => $package->name];
            }
        }

        return $requirers;
    }

    private function affects(SecurityAdvisory $advisory, ProjectPackage $package): bool
    {
        try {
            return Semver::satisfies($package->normalized_version, $advisory->affected_versions);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The list is about packages on Packagist, so leave out the organization's
     * own packages that happen to share a name.
     *
     * @param  Collection<int, ProjectPackage>  $packages
     */
    private function flagMalware(Project $project, Collection $packages): void
    {
        $listings = MalwareListing::query()->whereIn('package_name', $packages->pluck('name'))->get()->keyBy('package_name');

        $ownNames = $listings->isEmpty() ? [] : $project->organization->packages()
            ->whereNull('mirror_uuid')
            ->pluck('name')
            ->map(strtolower(...))
            ->all();

        foreach ($packages as $package) {
            $isMalware = ! in_array($package->name, $ownNames, true)
                && ($listings->get($package->name)?->affects($package->normalized_version) ?? false);

            $package->update(['is_malware' => $isMalware]);
        }
    }
}
