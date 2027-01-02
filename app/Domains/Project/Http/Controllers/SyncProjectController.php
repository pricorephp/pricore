<?php

namespace App\Domains\Project\Http\Controllers;

use App\Domains\Project\Contracts\Enums\ProjectSyncStatus;
use App\Domains\Project\Jobs\SyncRepositoryProjectsJob;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Project;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class SyncProjectController extends Controller
{
    use AuthorizesRequests;

    public function __invoke(Request $request, Organization $organization, Project $project): RedirectResponse
    {
        $this->authorize('deleteRepository', $organization);

        $discover = $request->boolean('discover');

        $project->repository->projects()->update(['sync_status' => ProjectSyncStatus::Pending]);
        SyncRepositoryProjectsJob::dispatch($project->repository, $discover);

        return $discover
            ? redirect()->route('organizations.projects.index', $organization)->with('status', 'Looking for other lock files. New projects show up here.')
            : back()->with('status', 'Pricore is reading the lock file.');
    }
}
