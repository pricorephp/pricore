<?php

namespace App\Domains\Composer\Actions;

use App\Domains\Repository\Contracts\Data\DistArchiveData;
use App\Domains\Repository\Jobs\RebuildDistArchiveJob;
use App\Models\DistArchive;
use App\Models\Package;
use Illuminate\Database\Eloquent\Builder;

class RequestDistArchiveRebuildAction
{
    /** Downloads fall back to source this long after a failed rebuild */
    public const FAILURE_WINDOW_MINUTES = 10;

    /**
     * Queue a rebuild of an archive whose file is gone. Only commits that had an
     * archive qualify: building any commit asked for would let a registry token
     * read commits that were never published.
     */
    public function handle(Package $package, string $version, string $reference): bool
    {
        if (! config('pricore.dist.enabled') || ! $package->hasRebuildableDists()) {
            return false;
        }

        $archive = DistArchive::query()
            ->where('package_uuid', $package->uuid)
            ->where('source_reference', $reference)
            ->whereHas('packageVersion', fn (Builder $query) => $query->matchingVersion($version))
            ->first();

        if (! $archive || ! DistArchiveData::isSafeStoredPath($archive->path)) {
            return false;
        }

        if ($archive->rebuild_failed_at?->isAfter(now()->subMinutes(self::FAILURE_WINDOW_MINUTES))) {
            return false;
        }

        RebuildDistArchiveJob::dispatch($archive);

        return true;
    }
}
