<?php

namespace App\Domains\Repository\Actions;

use App\Models\DistArchive;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PurgeDistArchiveFilesTask
{
    /**
     * Delete archive files for a set of packages before their rows disappear.
     *
     * Deleting a repository cascades packages, versions and archive rows at the
     * database level, which fires no model events. Without this the files are
     * stranded on disk with nothing left pointing at them.
     *
     * Call it in the transaction deleting the rows: the files go once it commits.
     *
     * @param  Collection<int, string>  $packageUuids
     * @return int Number of files deleted
     */
    public function handle(Collection $packageUuids): int
    {
        if ($packageUuids->isEmpty()) {
            return 0;
        }

        $disk = Storage::disk(config('pricore.dist.disk'));
        $deleted = 0;

        DistArchive::query()
            ->whereIn('package_uuid', $packageUuids->all())
            ->chunkById(500, function (Collection $archives) use ($disk, &$deleted) {
                $paths = $archives->pluck('path')->all();

                DB::afterCommit(fn () => $disk->delete($paths));
                $deleted += count($paths);
            }, 'uuid');

        return $deleted;
    }
}
