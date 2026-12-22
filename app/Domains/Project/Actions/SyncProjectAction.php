<?php

namespace App\Domains\Project\Actions;

use App\Domains\Project\Contracts\Data\LockedPackageData;
use App\Domains\Project\Contracts\Enums\ProjectSyncStatus;
use App\Domains\Project\Exceptions\InvalidLockFileException;
use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Contracts\Interfaces\GitProviderInterface;
use App\Models\Project;
use App\Models\ProjectPackage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SyncProjectAction
{
    /**
     * Raise this when the same files should lead to other stored packages.
     */
    private const string FORMAT = '1';

    public function __construct(
        protected ParseLockFileAction $parseLockFileAction,
        protected AssessProjectAction $assessProjectAction,
    ) {}

    /**
     * Bring the stored packages in line with composer.lock at the head of the
     * branch. Only the lock file and composer.json are read.
     *
     * @throws InvalidLockFileException
     * @throws ModelNotFoundException when the project was deleted in the meantime
     */
    public function handle(Project $project, GitProviderInterface $provider, RefData $branch): void
    {
        $lockFilePath = $project->filePath('composer.lock');
        $lockFile = $provider->getFileContent($branch->commit, $lockFilePath);

        if ($lockFile === null) {
            $this->store($project, [], [
                'sync_status' => ProjectSyncStatus::MissingLockFile,
                'content_hash' => null,
                'lock_commit' => null,
                'lock_changed_at' => null,
                'synced_branch' => $branch->name,
            ]);

            return;
        }

        $composerJson = $provider->getFileContent($branch->commit, $project->filePath('composer.json'));
        $contentHash = hash('sha256', implode("\0", [self::FORMAT, $lockFile, $composerJson]));

        if ($project->content_hash === $contentHash) {
            $project->update([
                'sync_status' => ProjectSyncStatus::Ok,
                'sync_error' => null,
                'synced_branch' => $branch->name,
                'last_synced_at' => now(),
            ]);

            return;
        }

        $packages = $this->parseLockFileAction->handle($lockFile, $composerJson);
        $lastCommit = $provider->getLastCommit($branch->commit, $lockFilePath);

        $this->store($project, $packages, [
            'sync_status' => ProjectSyncStatus::Ok,
            'content_hash' => $contentHash,
            'lock_commit' => $lastCommit?->sha,
            'lock_changed_at' => $lastCommit?->committedAt,
            'synced_branch' => $branch->name,
        ]);
    }

    /**
     * @param  array<string, LockedPackageData>  $packages
     * @param  array<string, mixed>  $attributes
     */
    private function store(Project $project, array $packages, array $attributes): void
    {
        $rows = array_map(fn (LockedPackageData $package) => [
            'uuid' => (string) Str::uuid(),
            'project_uuid' => $project->uuid,
            'name' => $package->name,
            'version' => $package->version,
            'normalized_version' => $package->normalizedVersion,
            'is_dev' => $package->isDev,
            'root_constraint' => $package->rootConstraint,
            'is_root_dev' => $package->isRootDev,
            'dependency_path' => json_encode($package->dependencyPath, JSON_THROW_ON_ERROR),
            'requirements' => json_encode($package->requirements, JSON_THROW_ON_ERROR),
            'abandoned' => $package->abandoned,
        ], array_values($packages));

        // Results and packages change together, so a page never shows a
        // project without the vulnerabilities it still has.
        DB::transaction(function () use ($project, $rows, $attributes) {
            Project::query()->whereKey($project->uuid)->lockForUpdate()->firstOrFail();

            $project->packages()->delete();

            foreach (array_chunk($rows, 100) as $chunk) {
                ProjectPackage::query()->insert($chunk);
            }

            $project->update([...$attributes, 'sync_error' => null, 'last_synced_at' => now()]);

            $this->assessProjectAction->handle($project);
        }, 3);
    }
}
