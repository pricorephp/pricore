<?php

namespace App\Domains\Repository\Actions;

use App\Domains\Repository\Contracts\Data\DistArchiveData;
use App\Domains\Repository\Contracts\Data\SyncRefResultData;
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
    ) {}

    /**
     * Build the archive of a version, saved or not yet, without recording it.
     * A failure is listed in the sync result; a rate limit also queues a retry
     * of the commit.
     */
    public function handle(
        GitProviderInterface $provider,
        PackageVersion $version,
        Package $package,
        Repository $repository,
        SyncRefResultData $result,
    ): ?DistArchiveData {
        try {
            $version->setRelation('package', $package);

            $dist = $this->createDistArchiveAction->handle($provider, $version, $repository->organization->slug);
            $error = $dist === null ? 'The provider returned no archive' : null;
        } catch (GitProviderRateLimitedException $e) {
            ReleaseWhenRateLimited::remember($repository->uuid, $e->retryAfter);
            $result->distRateLimited = true;

            if ($version->source_reference) {
                RetryDistArchivesJob::dispatch($repository->uuid, $version->source_reference)->delay($e->retryAfter);
            }

            $dist = null;
            $error = $e->getMessage();
        } catch (\Throwable $e) {
            Log::warning('Failed to create dist archive', [
                'package' => $package->name,
                'version' => $version->version,
                'reference' => $version->source_reference,
                'error' => $e->getMessage(),
            ]);

            $dist = null;
            $error = $e->getMessage();
        }

        if ($error !== null) {
            $result->distFailures[] = [
                'package' => $package->name,
                'version' => $version->version,
                'reference' => (string) $version->source_reference,
                'error' => $error,
            ];
        }

        return $dist;
    }
}
