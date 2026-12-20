<?php

namespace App\Domains\Repository\Actions;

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
        $repository->update([
            'sync_status' => RepositorySyncStatus::Pending,
            'sync_requested_at' => now(),
        ]);

        SyncRepositoryJob::dispatch($repository);
    }
}
