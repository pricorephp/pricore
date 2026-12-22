<?php

namespace App\Domains\Project\Actions;

use App\Domains\Project\Contracts\Enums\ProjectSyncStatus;
use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Contracts\Interfaces\GitProviderInterface;
use App\Models\Project;
use App\Models\Repository;

class DiscoverProjectsAction
{
    public const int LIMIT = 50;

    /**
     * Lock files below these directories belong to dependencies or tests.
     */
    private const array IGNORED_DIRECTORIES = ['vendor', 'node_modules', 'test', 'tests', 'fixtures', 'stubs'];

    /**
     * Add a project for every composer.lock that has none yet. The one that was
     * added on import, before the files were known, moves to the first of them.
     *
     * @return int The number of projects found that were not known yet
     */
    public function handle(Repository $repository, GitProviderInterface $provider, RefData $branch): int
    {
        $projects = Project::query()->whereBelongsTo($repository)->get()->keyBy('path');

        $paths = collect($provider->findFiles($branch->commit, 'composer.lock'))
            ->map(fn (string $file) => dirname($file) === '.' ? '' : dirname($file))
            ->reject(fn (string $path) => strlen($path) > 255 || $this->isIgnored($path))
            ->sort()
            ->reject(fn (string $path) => $projects->has($path))
            ->take(self::LIMIT)
            ->values();

        $placeholder = $projects->first(fn (Project $project) => $project->content_hash === null
            && $project->branch === null
            && $provider->getFileContent($branch->commit, $project->filePath('composer.lock')) === null);

        foreach ($paths as $path) {
            $attributes = ['name' => Project::nameFor($repository, $path), 'path' => $path, 'sync_status' => ProjectSyncStatus::Pending];

            if ($placeholder !== null) {
                $hasOwnName = $placeholder->name !== Project::nameFor($repository, $placeholder->path);
                $placeholder->update($hasOwnName ? [...$attributes, 'name' => $placeholder->name] : $attributes);
                $placeholder = null;

                continue;
            }

            Project::create([
                'organization_uuid' => $repository->organization_uuid,
                'repository_uuid' => $repository->uuid,
                ...$attributes,
            ]);
        }

        return $paths->count();
    }

    private function isIgnored(string $path): bool
    {
        foreach (explode('/', strtolower($path)) as $directory) {
            if (str_starts_with($directory, '.') && $directory !== '.' || in_array($directory, self::IGNORED_DIRECTORIES, true)) {
                return true;
            }
        }

        return false;
    }
}
