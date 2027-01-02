<?php

namespace App\Domains\Project\Actions;

use App\Domains\Activity\Actions\RecordActivityTask;
use App\Domains\Activity\Contracts\Enums\ActivityType;
use App\Domains\Project\Contracts\Enums\ProjectSyncStatus;
use App\Domains\Project\Jobs\SyncRepositoryProjectsJob;
use App\Domains\Repository\Actions\ExtractRepositoryNameAction;
use App\Domains\Repository\Actions\RegisterWebhookAction;
use App\Domains\Repository\Actions\ResolveUserGitCredentialAction;
use App\Domains\Repository\Contracts\Enums\GitProvider;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;

class ImportProjectsAction
{
    public function __construct(
        protected ResolveUserGitCredentialAction $resolveUserGitCredentialAction,
        protected ExtractRepositoryNameAction $extractRepositoryNameAction,
        protected RegisterWebhookAction $registerWebhookAction,
        protected RecordActivityTask $recordActivityTask,
    ) {}

    /**
     * Add projects for applications on a Git provider. Which lock files they
     * have, and thus how many projects a monorepo becomes, is found out by the
     * job, so that importing many at once stays fast.
     *
     * A project has a connection of its own, also when the same repository
     * provides packages, so that either can be removed without the other.
     *
     * @param  array<int, string>  $repoIdentifiers
     * @return int The number of repositories imported, without those that already have projects
     */
    public function handle(
        Organization $organization,
        GitProvider $provider,
        array $repoIdentifiers,
        User $user,
        ?string $gitCredentialUuid = null,
        ?string $sshKeyUuid = null,
    ): int {
        $isGenericGit = $provider === GitProvider::Git;
        $gitCredential = $isGenericGit ? null : $this->resolveUserGitCredentialAction->handle($user, $provider, $gitCredentialUuid);
        $connected = Repository::query()
            ->where('organization_uuid', $organization->uuid)
            ->where('provider', $provider)
            ->where('provides_packages', false)
            ->get(['repo_identifier', 'custom_base_url'])
            ->filter(fn (Repository $repository) => $provider->isSameInstance($gitCredential?->baseUrl(), $repository->custom_base_url))
            ->pluck('repo_identifier')
            ->all();
        $new = array_diff(array_unique($repoIdentifiers), $connected);

        foreach ($new as $repoIdentifier) {
            $repository = Repository::create([
                'organization_uuid' => $organization->uuid,
                'credential_user_uuid' => $isGenericGit ? null : $user->uuid,
                'git_credential_uuid' => $gitCredential?->uuid,
                'ssh_key_uuid' => $isGenericGit ? $sshKeyUuid : null,
                'name' => $this->extractRepositoryNameAction->handle($repoIdentifier, $provider),
                'provider' => $provider,
                'repo_identifier' => $repoIdentifier,
                'custom_base_url' => $gitCredential?->baseUrl(),
                'provides_packages' => false,
            ]);

            $project = Project::create([
                'organization_uuid' => $organization->uuid,
                'repository_uuid' => $repository->uuid,
                'name' => Project::nameFor($repository, ''),
                'sync_status' => ProjectSyncStatus::Pending,
            ]);

            // Only makes the secret for a webhook the user adds by hand
            if ($isGenericGit) {
                $this->registerWebhookAction->handle($repository);
            }

            $this->recordActivityTask->handle(
                organization: $organization,
                type: ActivityType::ProjectAdded,
                subject: $project,
                actor: $user,
                properties: ['name' => $project->name],
            );

            SyncRepositoryProjectsJob::dispatch($repository, discover: true);
        }

        return count($new);
    }
}
