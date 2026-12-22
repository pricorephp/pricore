<?php

namespace App\Domains\Repository\Jobs;

use App\Domains\Repository\Actions\CreateDistArchiveAction;
use App\Domains\Repository\Actions\RecordDistArchiveAction;
use App\Domains\Repository\Contracts\Enums\GitProvider;
use App\Domains\Repository\Jobs\Middleware\ReleaseWhenRateLimited;
use App\Domains\Repository\Services\GitProviders\GitProviderFactory;
use App\Models\PackageVersion;
use App\Models\Repository;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Retry only the archives. The ref already wrote its versions and contributed
 * its counts to the batch. All siblings at this commit share one download.
 */
class RetryDistArchivesJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $maxExceptions = 3;

    public int $uniqueFor = 21600;

    public function __construct(
        public string $repositoryUuid,
        public string $reference,
    ) {}

    public function uniqueId(): string
    {
        return "{$this->repositoryUuid}:{$this->reference}";
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        $repository = Repository::query()->find($this->repositoryUuid);

        return $repository ? [ReleaseWhenRateLimited::for($repository)] : [];
    }

    public function retryUntil(): Carbon
    {
        return now()->addHours(6);
    }

    public function handle(CreateDistArchiveAction $createDistArchiveAction, RecordDistArchiveAction $recordDistArchiveAction): void
    {
        $repository = Repository::query()->with('organization')->find($this->repositoryUuid);

        if (! config('pricore.dist.enabled') || ! $repository?->organization || $repository->provider === GitProvider::Git) {
            return;
        }

        $slug = $repository->organization->slug;
        $provider = GitProviderFactory::make($repository);
        $pending = PackageVersion::query()
            ->whereIn('package_uuid', $repository->packages()->select('uuid'))
            ->where('source_reference', $this->reference)
            ->whereNotNull('dist_failed_at')
            ->whereNull('dist_path');

        foreach ((clone $pending)->with('package')->lazyById(50, 'uuid') as $version) {
            $archive = $createDistArchiveAction->handle($provider, $version, $slug);

            if (! $archive) {
                continue;
            }

            // A branch may have moved or a normal sync may have succeeded
            // while the provider was streaming the archive. Never move it back.
            DB::transaction(function () use ($pending, $version, $recordDistArchiveAction, $archive, $slug) {
                $current = (clone $pending)->lockForUpdate()->find($version->uuid);

                if ($current && $current->source_path === $version->source_path) {
                    $current->setRelation('package', $version->package);
                    $recordDistArchiveAction->handle($current, $archive, $slug);
                }
            });
        }
    }
}
