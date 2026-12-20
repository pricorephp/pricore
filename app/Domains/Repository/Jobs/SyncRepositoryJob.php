<?php

namespace App\Domains\Repository\Jobs;

use App\Domains\Repository\Actions\ClaimSharedVersionsAction;
use App\Domains\Repository\Actions\CollectRefsAction;
use App\Domains\Repository\Actions\CreateGitCloneAction;
use App\Domains\Repository\Actions\CreateSyncLogAction;
use App\Domains\Repository\Actions\FilterChangedRefsAction;
use App\Domains\Repository\Actions\PruneEmptyRefsAction;
use App\Domains\Repository\Actions\RemoveStaleVersionsAction;
use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Contracts\Enums\RepositorySyncStatus;
use App\Domains\Repository\Contracts\Enums\SyncStatus;
use App\Domains\Repository\Events\RepositorySyncStatusUpdated;
use App\Domains\Repository\Exceptions\GitProviderRateLimitedException;
use App\Domains\Repository\Exceptions\SyncException;
use App\Domains\Repository\Jobs\Middleware\ReleaseWhenRateLimited;
use App\Domains\Repository\Services\GitProviders\GitProviderFactory;
use App\Models\Repository;
use App\Models\RepositorySyncLog;
use Carbon\CarbonInterface;
use Illuminate\Bus\Batch;
use Illuminate\Bus\BatchRepository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncRepositoryJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    /**
     * Failures that count against the job. Waiting out a rate limit releases
     * the job without one, bounded by retryUntil() instead of a number of tries.
     */
    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 300;

    /**
     * How long a batch counts as running. Its jobs give up after as long, so a
     * batch still unfinished by then was lost and must not block syncs forever.
     */
    public const RUNNING_BATCH_HOURS = 6;

    /**
     * Declared with a default rather than promoted, so jobs queued before this
     * property existed still unserialize with it set.
     */
    public bool $force = false;

    public function __construct(
        public Repository $repository,
        bool $force = false,
    ) {
        $this->force = $force;
    }

    public function uniqueId(): string
    {
        return "sync-repository-{$this->repository->uuid}";
    }

    /**
     * A sync run inline, such as from the console, has no queue to wait on and
     * fails on a rate limit instead. The unique lock expires long before a rate
     * limit resets, so several syncs may be waiting for it: they run one at a
     * time, and each sees the batch the one before it dispatched.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        if (! $this->isQueued()) {
            return [];
        }

        return [
            (new WithoutOverlapping($this->uniqueId()))->releaseAfter(30)->expireAfter($this->timeout + 30),
            new ReleaseWhenRateLimited($this->repository->uuid),
        ];
    }

    public function retryUntil(): Carbon
    {
        return now()->addHours(self::RUNNING_BATCH_HOURS);
    }

    public function handle(
        CreateSyncLogAction $createSyncLogAction,
        CollectRefsAction $collectRefsAction,
        ClaimSharedVersionsAction $claimSharedVersionsAction,
        CreateGitCloneAction $createGitCloneAction,
        FilterChangedRefsAction $filterChangedRefsAction,
        RemoveStaleVersionsAction $removeStaleVersionsAction,
        PruneEmptyRefsAction $pruneEmptyRefsAction,
    ): void {
        if ($this->deferWhileBatchRuns()) {
            return;
        }

        $syncLog = $createSyncLogAction->handle($this->repository);

        event(new RepositorySyncStatusUpdated(
            organizationUuid: $this->repository->organization_uuid,
            repositoryUuid: $this->repository->uuid,
            syncStatus: RepositorySyncStatus::Pending,
            lastSyncedAt: $this->repository->last_synced_at?->toISOString(),
        ));

        try {
            $fullSyncRequestedAt = $this->claimSyncRequests();

            $provider = GitProviderFactory::make($this->repository);

            $provider->ensureRepositoryAccess();

            $refs = $claimSharedVersionsAction->handle($this->repository, $collectRefsAction->handle($provider));

            $totalRefs = $refs->all->count();
            // A forced sync revisits every ref, e.g. after the package paths changed
            $filteredRefs = $this->force || $fullSyncRequestedAt !== null
                ? $refs
                : $filterChangedRefsAction->handle($refs, $this->repository);
            $skippedCount = $totalRefs - $filteredRefs->all->count();

            $staleVersionsRemoved = $removeStaleVersionsAction->handle($this->repository, $refs);
            $pruneEmptyRefsAction->handle($this->repository, $refs);

            $syncLog->update([
                'versions_removed' => $staleVersionsRemoved,
                'details' => [
                    'tags_found' => $refs->tags->count(),
                    'branches_found' => $refs->branches->count(),
                    'total_refs' => $totalRefs,
                    'refs_filtered' => $skippedCount,
                    'refs_to_sync' => $filteredRefs->all->count(),
                    'stale_versions_removed' => $staleVersionsRemoved,
                ],
            ]);

            if ($skippedCount > 0) {
                Log::info('Filtered unchanged refs', [
                    'repository' => $this->repository->name,
                    'total_refs' => $totalRefs,
                    'filtered' => $skippedCount,
                    'remaining' => $filteredRefs->all->count(),
                ]);
            }

            if ($filteredRefs->all->count() === 0) {
                $this->completeSyncLogEmpty($syncLog);
                $this->clearFullSyncRequest($fullSyncRequestedAt);
                $this->runAgainIfRequested();

                return;
            }

            $clonePath = $createGitCloneAction->handle($this->repository);

            $jobs = collect($filteredRefs->all->toArray())->map(
                fn (array $refData) => new SyncRefJob(
                    $this->repository,
                    RefData::from($refData),
                    $clonePath,
                )
            )->all();

            // Capture only primitive values for the closure to avoid serialization issues
            $syncLogUuid = $syncLog->uuid;
            $repositoryUuid = $this->repository->uuid;

            $batch = Bus::batch($jobs)
                ->name("sync-repository:{$this->repository->uuid}")
                ->allowFailures()
                ->finally(function (Batch $batch) use ($syncLogUuid, $repositoryUuid, $clonePath) {
                    CompleteSyncBatchJob::dispatchSync(
                        $syncLogUuid,
                        $repositoryUuid,
                        $clonePath,
                        $batch->id,
                    );
                })
                ->dispatch();

            $syncLog->update(['batch_id' => $batch->id]);
            $this->clearFullSyncRequest($fullSyncRequestedAt);

            Log::info('Repository sync batch dispatched', [
                'repository' => $this->repository->name,
                'batch_id' => $batch->id,
                'total_jobs' => count($jobs),
            ]);
        } catch (Throwable $e) {
            // Released by the middleware until the limit resets, not a failure
            if ($this->isQueued() && GitProviderRateLimitedException::find($e) !== null) {
                $syncLog->delete();

                throw $e;
            }

            $this->handleSyncFailure($syncLog, $e);

            throw $e;
        }
    }

    /**
     * Failures inside handle() are recorded there. The worker giving up on the
     * job, after a timeout or a rate limit that outlasted retryUntil(), is not.
     */
    public function failed(?Throwable $exception): void
    {
        if (! $exception instanceof MaxAttemptsExceededException) {
            return;
        }

        if ($exception instanceof TimeoutExceededException) {
            // Runs do not overlap, so a pending log without a batch is this run's
            $syncLog = $this->repository->syncLogs()
                ->where('status', SyncStatus::Pending)
                ->whereNull('batch_id')
                ->latest('started_at')
                ->first();

            if ($syncLog !== null) {
                $this->handleSyncFailure($syncLog, new SyncException('The sync timed out.', previous: $exception));
            }

            return;
        }

        // A waiting job keeps no sync log, so one started since it was queued
        // belongs to a newer sync that took over, whose outcome stands
        $queuedAt = $this->job?->payload()['createdAt'] ?? null;

        if (is_int($queuedAt) && $this->repository->syncLogs()->where('started_at', '>=', Carbon::createFromTimestamp($queuedAt))->exists()) {
            return;
        }

        $this->handleSyncFailure(
            app(CreateSyncLogAction::class)->handle($this->repository),
            new SyncException('The sync could not start: the Git provider rate limit did not reset in time. Try again later.', previous: $exception),
        );
    }

    protected function isQueued(): bool
    {
        return $this->job !== null && ! $this->job instanceof SyncJob;
    }

    /**
     * The unique lock is released once the batch is dispatched, while its jobs
     * may run for a long time after. A sync started meanwhile would queue every
     * ref the batch has not reached yet a second time, so it is recorded as a
     * request instead, and the batch completion starts one sync for all of them.
     */
    protected function deferWhileBatchRuns(): bool
    {
        if (! $this->hasRunningBatch()) {
            return false;
        }

        $this->repository->update([
            $this->force ? 'full_sync_requested_at' : 'sync_requested_at' => now(),
        ]);

        // The batch may have completed before the request was recorded, too
        // late to see it; then this sync runs after all
        if (! $this->hasRunningBatch()) {
            return false;
        }

        Log::info('Repository sync deferred until the running batch completes', [
            'repository' => $this->repository->name,
            'force' => $this->force,
        ]);

        return true;
    }

    /**
     * @phpstan-impure
     */
    protected function hasRunningBatch(): bool
    {
        $batchId = $this->repository->syncLogs()
            ->where('status', SyncStatus::Pending)
            ->whereNotNull('batch_id')
            ->where('started_at', '>=', now()->subHours(self::RUNNING_BATCH_HOURS))
            ->latest('started_at')
            ->value('batch_id');

        if (! is_string($batchId)) {
            return false;
        }

        $batch = app(BatchRepository::class)->find($batchId);

        return $batch !== null && ! $batch->finished() && ! $batch->cancelled();
    }

    /**
     * Takes on the requests made so far, before the refs are listed: a request
     * made while this job was queued could not queue a job of its own, as this
     * one holds the unique lock. A sync request is cleared right away, so one
     * still set when this run ends came after the refs were listed. Timestamps
     * are stored to the second, too coarse to tell that apart afterwards.
     *
     * A full sync request is cleared only once its sync has started, so it
     * survives a failure; returns when it was made.
     */
    protected function claimSyncRequests(): ?CarbonInterface
    {
        $this->repository->refresh();

        Repository::query()
            ->whereKey($this->repository->uuid)
            ->update(['sync_requested_at' => null]);

        return $this->repository->full_sync_requested_at;
    }

    /**
     * Only the request this run acted on is cleared; a newer one made while it
     * ran stays, and starts another sync.
     */
    protected function clearFullSyncRequest(?CarbonInterface $fullSyncRequestedAt): void
    {
        if ($fullSyncRequestedAt === null) {
            return;
        }

        Repository::query()
            ->whereKey($this->repository->uuid)
            ->where('full_sync_requested_at', '<=', $fullSyncRequestedAt)
            ->update(['full_sync_requested_at' => null]);
    }

    /**
     * A batch completion starts the sync for requests made while it ran. Without
     * a batch, this job is put back on the queue for them: it still holds the
     * unique lock, so a job dispatched now would be dropped.
     */
    protected function runAgainIfRequested(): void
    {
        if (! $this->isQueued()) {
            return;
        }

        $requested = Repository::query()
            ->whereKey($this->repository->uuid)
            ->where(fn ($query) => $query->whereNotNull('sync_requested_at')->orWhereNotNull('full_sync_requested_at'))
            ->exists();

        if ($requested) {
            Log::info('Repository sync requested again while it ran', [
                'repository' => $this->repository->name,
            ]);

            $this->release();
        }
    }

    protected function completeSyncLogEmpty(RepositorySyncLog $syncLog): void
    {
        $syncLog->update([
            'status' => SyncStatus::Success,
            'completed_at' => now(),
            'versions_added' => 0,
            'versions_updated' => 0,
            'versions_skipped' => 0,
            'versions_failed' => 0,
        ]);

        $this->repository->update([
            'sync_status' => RepositorySyncStatus::Ok,
            'last_synced_at' => now(),
        ]);

        $this->repository->refresh();

        event(new RepositorySyncStatusUpdated(
            organizationUuid: $this->repository->organization_uuid,
            repositoryUuid: $this->repository->uuid,
            syncStatus: RepositorySyncStatus::Ok,
            lastSyncedAt: $this->repository->last_synced_at?->toISOString(),
        ));

        Log::info('Repository sync completed (no refs)', [
            'repository' => $this->repository->name,
        ]);
    }

    protected function handleSyncFailure(RepositorySyncLog $syncLog, Throwable $e): void
    {
        $syncLog->update([
            'status' => SyncStatus::Failed,
            'completed_at' => now(),
            'error_message' => $e->getMessage(),
        ]);

        $this->repository->update([
            'sync_status' => RepositorySyncStatus::Failed,
        ]);

        event(new RepositorySyncStatusUpdated(
            organizationUuid: $this->repository->organization_uuid,
            repositoryUuid: $this->repository->uuid,
            syncStatus: RepositorySyncStatus::Failed,
            lastSyncedAt: $this->repository->last_synced_at?->toISOString(),
        ));

        Log::error('Repository sync failed', [
            'repository' => $this->repository->name,
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
        ]);
    }
}
