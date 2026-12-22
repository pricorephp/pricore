<?php

namespace App\Domains\Project\Contracts\Data;

use App\Domains\Project\Contracts\Enums\ProjectSyncStatus;
use App\Domains\Repository\Services\GitProviders\GenericGitProvider;
use App\Models\Project;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class ProjectData extends Data
{
    /**
     * @param  array<int, MatchedPackageData>  $matchedPackages
     */
    public function __construct(
        public string $uuid,
        public string $name,
        public string $path,
        public string $provider,
        public string $repositoryIdentifier,
        public ?string $repositoryUrl,
        /** The chosen branch, or null to follow the default branch */
        public ?string $branch,
        /** The branch that was last read */
        public ?string $syncedBranch,
        public ProjectSyncStatus $syncStatus,
        public string $syncStatusLabel,
        public ?string $syncError,
        public ?CarbonInterface $lockChangedAt,
        public ?CarbonInterface $lastSyncedAt,
        /** Null while there is nothing to tell: no lock file was read or scanning is off */
        public ?ProjectProblemCountsData $problemCounts,
        /** Packages that match the search, on the list of projects */
        public array $matchedPackages = [],
        public int $matchedPackagesCount = 0,
    ) {}

    /**
     * @param  array<int, MatchedPackageData>  $matchedPackages
     */
    public static function fromModel(Project $project, ?ProjectProblemCountsData $problemCounts, array $matchedPackages = [], int $matchedPackagesCount = 0): self
    {
        $repository = $project->repository;
        // A clone URL can hold a token, and every member sees this.
        $repositoryIdentifier = GenericGitProvider::redactUrlCredentials($repository->repo_identifier);

        return new self(
            uuid: $project->uuid,
            name: $project->name,
            path: $project->path,
            provider: $repository->provider->value,
            repositoryIdentifier: $repositoryIdentifier,
            repositoryUrl: $repositoryIdentifier === $repository->repo_identifier
                ? $repository->provider->repositoryUrl($repository->repo_identifier, $repository->custom_base_url)
                : null,
            branch: $project->branch,
            syncedBranch: $project->synced_branch,
            syncStatus: $project->sync_status,
            syncStatusLabel: $project->sync_status->label(),
            syncError: $project->sync_error,
            lockChangedAt: $project->lock_changed_at,
            lastSyncedAt: $project->last_synced_at,
            problemCounts: $project->content_hash === null ? null : $problemCounts,
            matchedPackages: $matchedPackages,
            matchedPackagesCount: $matchedPackagesCount,
        );
    }
}
