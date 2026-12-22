<?php

namespace App\Domains\Project\Jobs;

use App\Domains\Project\Actions\DiscoverProjectsAction;
use App\Domains\Project\Actions\SyncProjectAction;
use App\Domains\Project\Contracts\Enums\ProjectSyncStatus;
use App\Domains\Project\Events\ProjectUpdated;
use App\Domains\Project\Exceptions\InvalidLockFileException;
use App\Domains\Repository\Actions\CleanupGitCloneAction;
use App\Domains\Repository\Actions\CreateGitCloneAction;
use App\Domains\Repository\Actions\RegisterWebhookAction;
use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Exceptions\GitProviderException;
use App\Domains\Repository\Exceptions\GitProviderRateLimitedException;
use App\Domains\Repository\Jobs\Middleware\ReleaseWhenRateLimited;
use App\Domains\Repository\Services\GitProviders\CachedGitProvider;
use App\Domains\Repository\Services\GitProviders\GitProviderFactory;
use App\Models\Project;
use App\Models\Repository;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads the lock files of every project in a repository. Unique only while
 * queued: once it runs, a push may be too late for it and queues another.
 */
class SyncRepositoryProjectsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    /**
     * Failures that count against the job. Waiting out a rate limit releases
     * the job without one, bounded by retryUntil() instead of a number of tries.
     */
    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 300;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public Repository $repository,
        /** Look for lock files that have no project yet */
        public bool $discover = false,
    ) {}

    public function uniqueId(): string
    {
        return "sync-projects-{$this->repository->uuid}".($this->discover ? '-discover' : '');
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        if ($this->job === null || $this->job instanceof SyncJob) {
            return [];
        }

        return [
            (new WithoutOverlapping("sync-projects-{$this->repository->uuid}"))->releaseAfter(10)->expireAfter($this->timeout + 30),
            new ReleaseWhenRateLimited($this->repository->uuid),
        ];
    }

    public function retryUntil(): Carbon
    {
        return now()->addHours(6);
    }

    public function handle(
        DiscoverProjectsAction $discoverProjectsAction,
        SyncProjectAction $syncProjectAction,
        CreateGitCloneAction $createGitCloneAction,
        CleanupGitCloneAction $cleanupGitCloneAction,
        RegisterWebhookAction $registerWebhookAction,
    ): void {
        $projects = $this->projects();

        if ($projects->isEmpty()) {
            return;
        }

        $clonePath = null;

        try {
            $remote = GitProviderFactory::make($this->repository);
            $remote->ensureRepositoryAccess();
            $defaultBranch = $remote->resolveBranch();

            $clonePath = $createGitCloneAction->handle($this->repository);
            $provider = $clonePath === null ? $remote : new CachedGitProvider($clonePath, $this->repository->repo_identifier);

            // The project made on import is a placeholder until a lock file has
            // been read, which may still turn up somewhere else than in the root.
            $isPlaceholder = $projects->count() === 1 && $projects[0]->path === '' && $projects[0]->content_hash === null;

            if (($this->discover || $isPlaceholder) && $discoverProjectsAction->handle($this->repository, $provider, $defaultBranch) > 0) {
                $projects = $this->projects();
            }

            /** @var array<string, RefData> $branches */
            $branches = [];

            foreach ($projects as $project) {
                try {
                    $branch = $project->branch === null
                        ? $defaultBranch
                        : $branches[$project->branch] ??= $remote->resolveBranch($project->branch);

                    $syncProjectAction->handle($project, $provider, $branch);
                } catch (ModelNotFoundException) {
                    // Deleted in the meantime
                    continue;
                } catch (GitProviderException|InvalidLockFileException $e) {
                    if (GitProviderRateLimitedException::find($e) !== null) {
                        throw $e;
                    }

                    $this->markFailed($project, $e->getMessage());
                }

                event(new ProjectUpdated($project->organization_uuid, $project->uuid));
            }
        } catch (Throwable $e) {
            // Released by the middleware until the limit resets, not a failure
            if (GitProviderRateLimitedException::find($e) !== null && $this->middleware() !== []) {
                throw $e;
            }

            $this->markAllFailed($e);

            // Wrong credentials or a removed repository are for the user to
            // solve, and are shown with the project.
            if (! $e instanceof GitProviderException) {
                throw $e;
            }

            return;
        } finally {
            if ($clonePath !== null) {
                $cleanupGitCloneAction->handle($clonePath);
            }
        }

        if ($this->repository->projects()->exists() && $this->repository->webhook_id === null && $this->repository->provider->supportsAutomaticWebhooks()) {
            $registerWebhookAction->handle($this->repository);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->markAllFailed($exception);
    }

    private function markAllFailed(?Throwable $exception): void
    {
        $message = $exception instanceof GitProviderException
            ? $exception->getMessage()
            : 'Something went wrong while reading the lock file. The logs show the cause.';

        Log::error('Project sync failed', [
            'repository' => $this->repository->name,
            'error' => $exception?->getMessage(),
        ]);

        foreach ($this->projects() as $project) {
            $this->markFailed($project, $message);

            event(new ProjectUpdated($project->organization_uuid, $project->uuid));
        }
    }

    /**
     * What was read before stays, as it is still the best known state.
     */
    private function markFailed(Project $project, string $message): void
    {
        $project->update(['sync_status' => ProjectSyncStatus::Failed, 'sync_error' => $message]);
    }

    /**
     * @return Collection<int, Project>
     */
    private function projects(): Collection
    {
        return Project::query()->whereBelongsTo($this->repository)->with('organization')->orderBy('path')->get();
    }
}
