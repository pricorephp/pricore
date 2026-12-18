<?php

namespace App\Domains\Mirror\Actions;

use App\Domains\Repository\Actions\PurgeDistArchiveFilesTask;
use App\Models\Mirror;
use Illuminate\Support\Facades\DB;

class DeleteMirrorAction
{
    public function __construct(
        protected PurgeDistArchiveFilesTask $purgeDistArchiveFilesTask,
    ) {}

    /**
     * Delete a mirror. Its packages are kept, no longer synced, unless they
     * are deleted along with it.
     */
    public function handle(Mirror $mirror, bool $deletePackages = false): void
    {
        if (! $deletePackages) {
            $mirror->delete();

            return;
        }

        $packageUuids = $mirror->packages()->pluck('uuid');

        // Versions and archive rows cascade at the database level, which fires
        // no model events. Clear the files while the rows still exist.
        $this->purgeDistArchiveFilesTask->handle($packageUuids);

        DB::transaction(function () use ($mirror) {
            $mirror->packages()->delete();
            $mirror->delete();
        });
    }
}
