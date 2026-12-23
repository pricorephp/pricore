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

        DB::transaction(function () use ($mirror) {
            // Versions and archive rows cascade at the database level, which fires
            // no model events. Clear the files while the rows still exist.
            $this->purgeDistArchiveFilesTask->handle($mirror->packages()->pluck('uuid'));

            $mirror->packages()->delete();
            $mirror->delete();
        });
    }
}
