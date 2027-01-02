<?php

namespace App\Domains\Project\Http\Controllers;

use App\Domains\Organization\Contracts\Data\GitCredentialData;
use App\Domains\Organization\Contracts\Data\OrganizationData;
use App\Domains\Organization\Contracts\Data\OrganizationSshKeyData;
use App\Domains\Project\Actions\CountProjectProblemsAction;
use App\Domains\Project\Actions\DeleteProjectAction;
use App\Domains\Project\Actions\ImportProjectsAction;
use App\Domains\Project\Actions\ListHiddenPackageNamesAction;
use App\Domains\Project\Actions\ListProjectPackagesAction;
use App\Domains\Project\Actions\ListProjectProblemsAction;
use App\Domains\Project\Actions\ListProjectsAction;
use App\Domains\Project\Contracts\Data\ProjectData;
use App\Domains\Project\Http\Requests\ImportProjectsRequest;
use App\Domains\Project\Http\Requests\UpdateProjectRequest;
use App\Domains\Repository\Actions\RequestRepositorySyncAction;
use App\Domains\Repository\Contracts\Data\RepositoryData;
use App\Domains\Repository\Contracts\Enums\GitProvider;
use App\Domains\Security\Contracts\Data\AdvisorySyncStatusData;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrganizationSshKey;
use App\Models\Project;
use App\Models\User;
use App\Models\UserGitCredential;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use UnexpectedValueException;

class ProjectController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request, Organization $organization, ListProjectsAction $listProjectsAction): Response
    {
        $this->authorize('view', $organization);

        /** @var User $user */
        $user = $request->user();
        $canManageProjects = $user->can('deleteRepository', $organization);
        $search = $request->string('search')->trim()->limit(255, '')->toString();

        try {
            $projects = $listProjectsAction->handle($organization, $user, $search);
            $searchError = null;
        } catch (UnexpectedValueException) {
            $projects = [];
            $searchError = 'That version is not one Composer understands. Try something like "monolog/monolog <3.0".';
        }

        $gitCredentials = $canManageProjects
            ? $user->gitCredentials()->orderBy('provider')->oldest()->get()
            : collect();

        return Inertia::render('organizations/projects', [
            'organization' => OrganizationData::fromModel($organization),
            'projects' => $projects,
            'hasProjects' => fn () => $organization->projects()->exists(),
            'search' => $search,
            'searchError' => $searchError,
            'canManageProjects' => $canManageProjects,
            'advisorySyncStatus' => fn () => AdvisorySyncStatusData::current(),
            'gitCredentials' => $gitCredentials->map(fn (UserGitCredential $userGitCredential) => GitCredentialData::fromModel($userGitCredential)),
            'sshKeys' => fn () => $canManageProjects
                ? $organization->sshKeys()->orderBy('name')->get()->map(fn (OrganizationSshKey $organizationSshKey) => OrganizationSshKeyData::fromModel($organizationSshKey))
                : [],
        ]);
    }

    public function store(ImportProjectsRequest $request, Organization $organization, ImportProjectsAction $importProjectsAction): RedirectResponse
    {
        $this->authorize('deleteRepository', $organization);

        /** @var User $user */
        $user = $request->user();

        $imported = $importProjectsAction->handle(
            organization: $organization,
            provider: GitProvider::from($request->validated('provider')),
            repoIdentifiers: array_column($request->validated('repositories'), 'repo_identifier'),
            user: $user,
            gitCredentialUuid: $request->validated('git_credential_uuid'),
            sshKeyUuid: $request->validated('ssh_key_uuid'),
        );

        return redirect()
            ->route('organizations.projects.index', $organization)
            ->with('status', match ($imported) {
                0 => 'These projects were already added.',
                1 => 'Project added. Pricore is reading its lock file.',
                default => "{$imported} projects added. Pricore is reading their lock files.",
            });
    }

    public function show(
        Request $request,
        Organization $organization,
        Project $project,
        ListProjectProblemsAction $listProjectProblemsAction,
        ListProjectPackagesAction $listProjectPackagesAction,
        CountProjectProblemsAction $countProjectProblemsAction,
        ListHiddenPackageNamesAction $listHiddenPackageNamesAction,
    ): Response {
        $this->authorize('view', $organization);

        $project->setRelation('organization', $organization);
        $user = $request->user();

        return Inertia::render('organizations/projects/show', [
            'organization' => OrganizationData::fromModel($organization),
            'project' => fn () => ProjectData::fromModel(
                $project,
                $organization->security_audits_enabled
                    ? $countProjectProblemsAction->handle([$project->uuid], $listHiddenPackageNamesAction->handle($user, $organization))[$project->uuid]
                    : null,
            ),
            'problems' => fn () => $organization->security_audits_enabled
                ? $listProjectProblemsAction->handle($project, $user)
                : null,
            'packages' => Inertia::defer(fn () => $listProjectPackagesAction->handle($project, $user)),
            'advisorySyncStatus' => fn () => AdvisorySyncStatusData::current(),
            'canManageProject' => $user?->can('deleteRepository', $organization) ?? false,
        ]);
    }

    public function edit(Organization $organization, Project $project): Response
    {
        $this->authorize('deleteRepository', $organization);

        return Inertia::render('organizations/projects/edit', [
            'organization' => OrganizationData::fromModel($organization),
            'project' => ProjectData::fromModel($project, null),
            'repository' => RepositoryData::fromModel($project->repository, includeWebhookSecret: true),
        ]);
    }

    public function update(UpdateProjectRequest $request, Organization $organization, Project $project, RequestRepositorySyncAction $requestRepositorySyncAction): RedirectResponse
    {
        $this->authorize('deleteRepository', $organization);

        $project->update($request->safe()->only(['name', 'branch']));

        if ($project->wasChanged('branch')) {
            $requestRepositorySyncAction->handle($project->repository);
        }

        return redirect()
            ->route('organizations.projects.show', [$organization, $project])
            ->with('status', 'Project updated.');
    }

    public function destroy(Request $request, Organization $organization, Project $project, DeleteProjectAction $deleteProjectAction): RedirectResponse
    {
        $this->authorize('deleteRepository', $organization);

        /** @var User $user */
        $user = $request->user();

        $deleteProjectAction->handle($project, $user);

        return redirect()
            ->route('organizations.projects.index', $organization)
            ->with('status', 'Project deleted.');
    }
}
