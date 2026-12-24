<?php

namespace App\Domains\Repository\Actions;

use App\Domains\Project\Contracts\Enums\ProjectSyncStatus;
use App\Domains\Project\Jobs\SyncRepositoryProjectsJob;
use App\Domains\Repository\Contracts\Enums\RepositorySyncStatus;
use App\Domains\Repository\Jobs\SyncRepositoryJob;
use App\Models\Repository;

class RequestRepositorySyncAction
{
    /**
     * The request is recorded before the dispatch, which is dropped while a sync
     * already holds the unique lock. That sync, or the batch it started, then
     * starts another one for a request it came too late to cover.
     */
    public function handle(Repository $repository): void
    {
        if (! $repository->provides_packages) {
            $repository->projects()->update(['sync_status' => ProjectSyncStatus::Pending]);
            SyncRepositoryProjectsJob::dispatch($repository);

            return;
        }

        $repository->update([
            'sync_status' => RepositorySyncStatus::Pending,
            'sync_requested_at' => now(),
        ]);

        SyncRepositoryJob::dispatch($repository);
    }
}
