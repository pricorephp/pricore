<?php

namespace App\Domains\Repository\Actions;

use App\Domains\Repository\Contracts\Interfaces\GitProviderInterface;
use App\Domains\Repository\Exceptions\GitProviderRateLimitedException;
use App\Domains\Repository\Jobs\Middleware\ReleaseWhenRateLimited;
use App\Domains\Repository\Jobs\RetryDistArchivesJob;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\Repository;
use Illuminate\Support\Facades\Log;

class SyncDistArchiveAction
{
    public function __construct(
        protected CreateDistArchiveAction $createDistArchiveAction,
        protected RecordDistArchiveAction $recordDistArchiveAction,
    ) {}

    public function handle(
        GitProviderInterface $provider,
        PackageVersion $version,
        Package $package,
        Repository $repository,
    ): void {
        try {
            $version->setRelation('package', $package);
            $organizationSlug = $repository->organization->slug;

            $dist = $this->createDistArchiveAction->handle($provider, $version, $organizationSlug);

            if ($dist) {
                $this->recordDistArchiveAction->handle($version, $dist, $organizationSlug);

                return;
            }
        } catch (GitProviderRateLimitedException $e) {
            $version->update(['dist_failed_at' => now()]);
            ReleaseWhenRateLimited::remember($repository->uuid, $e->retryAfter);

            if ($version->source_reference) {
                RetryDistArchivesJob::dispatch($repository->uuid, $version->source_reference)->delay($e->retryAfter);
            }

            return;
        } catch (\Throwable $e) {
            Log::warning('Failed to create dist archive', [
                'package' => $package->name,
                'version' => $version->version,
                'error' => $e->getMessage(),
            ]);
        }

        // Marks the version for a retry on the next sync.
        $version->update(['dist_failed_at' => now()]);
    }
}
