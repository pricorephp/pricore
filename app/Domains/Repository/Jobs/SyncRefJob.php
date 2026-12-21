<?php

namespace App\Domains\Repository\Jobs;

use App\Domains\Repository\Actions\SyncRefAction;
use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Contracts\Data\SyncRefResultData;
use App\Domains\Repository\Contracts\Enums\GitProvider;
use App\Domains\Repository\Contracts\Interfaces\GitProviderInterface;
use App\Domains\Repository\Exceptions\GitProviderRateLimitedException;
use App\Domains\Repository\Jobs\Middleware\ReleaseWhenRateLimited;
use App\Domains\Repository\Services\GitProviders\CachedGitProvider;
use App\Domains\Repository\Services\GitProviders\GitProviderFactory;
use App\Models\Repository;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncRefJob implements ShouldQueue
{
    use Batchable, Queueable;

    /**
     * Building a dist archive downloads the repository at the ref, which can
     * outlast the worker's default timeout.
     */
    public int $timeout = 300;

    /**
     * Failures that count against the job. Waiting out a rate limit releases
     * the job without one, bounded by retryUntil() instead of a number of tries.
     */
    public int $maxExceptions = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [5, 30, 60];

    public function __construct(
        public Repository $repository,
        public RefData $ref,
        public ?string $clonePath = null,
    ) {}

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new ReleaseWhenRateLimited($this->repository->uuid)];
    }

    public function retryUntil(): Carbon
    {
        return now()->addHours(6);
    }

    public function handle(SyncRefAction $syncRefAction): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $provider = $this->createProvider();

        try {
            $result = $syncRefAction->handle($provider, $this->repository, $this->ref);

            $this->incrementCounters($result);
        } catch (Throwable $e) {
            // Released by the middleware until the limit resets, not a failure
            if (GitProviderRateLimitedException::find($e) !== null) {
                throw $e;
            }

            Log::error('Failed to sync ref', [
                'repository' => $this->repository->name,
                'ref' => $this->ref->name,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            throw $e;
        }
    }

    protected function createProvider(): GitProviderInterface
    {
        if ($this->clonePath && $this->repository->provider === GitProvider::Git) {
            return new CachedGitProvider(
                $this->clonePath,
                $this->repository->repo_identifier,
            );
        }

        return GitProviderFactory::make($this->repository);
    }

    protected function incrementCounters(SyncRefResultData $result): void
    {
        $counters = [
            'added' => $result->added,
            'updated' => $result->updated,
            'skipped' => $result->skipped,
            'removed' => $result->removed,
        ];

        foreach ($counters as $counter => $count) {
            if ($count > 0) {
                $this->incrementCounter($counter, $count);
            }
        }

        $this->appendDistFailures($result->distFailures);
    }

    /**
     * @param  array<int, array{package: string, version: string, reference: string, error: string}>  $failures
     */
    protected function appendDistFailures(array $failures): void
    {
        $batch = $this->batch();

        if (! $batch || $failures === []) {
            return;
        }

        $key = "sync-batch:{$batch->id}:dist_failures";

        // Refs of a batch sync in parallel, so the read-modify-write needs a lock
        Cache::lock("{$key}:lock", 10)->block(10, function () use ($key, $failures) {
            Cache::put($key, [...Cache::get($key, []), ...$failures], now()->addDay());
        });
    }

    protected function incrementCounter(string $counter, int $count = 1): void
    {
        if (! $this->batchId) {
            return;
        }

        Cache::increment("sync-batch:{$this->batchId}:{$counter}", $count);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('SyncRefJob failed permanently', [
            'repository' => $this->repository->name ?? 'unknown',
            'repository_uuid' => $this->repository->uuid ?? 'unknown',
            'ref' => $this->ref->name ?? 'unknown',
            'clone_path' => $this->clonePath,
            'error' => $exception?->getMessage() ?? 'No exception provided',
            'exception_class' => $exception ? get_class($exception) : 'none',
            'trace' => $exception?->getTraceAsString(),
        ]);

        $this->incrementCounter('failed');
    }
}
