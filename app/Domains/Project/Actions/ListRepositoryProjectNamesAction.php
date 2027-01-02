<?php

namespace App\Domains\Project\Actions;

use App\Models\Project;
use App\Models\Repository;

class ListRepositoryProjectNamesAction
{
    /**
     * The projects that would miss a package if the repository were deleted.
     *
     * @return array<int, string>
     */
    public function handle(Repository $repository): array
    {
        $packageNames = $repository->packages()->pluck('name')->map(strtolower(...));

        return Project::query()
            ->where('organization_uuid', $repository->organization_uuid)
            ->whereHas('packages', fn ($query) => $query->whereIn('name', $packageNames))
            ->orderBy('name')
            ->pluck('name')
            ->all();
    }
}
