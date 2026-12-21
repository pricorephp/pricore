<?php

namespace App\Domains\Mirror\Jobs;

use App\Domains\Mirror\Actions\CreateMirrorSyncLogAction;
use App\Domains\Mirror\Actions\RemoveStaleMirrorVersionsAction;
use App\Domains\Mirror\Actions\ResolveMirrorReferenceTask;
use App\Domains\Mirror\Events\MirrorSyncStatusUpdated;
use App\Domains\Mirror\Exceptions\MirrorSyncException;
use App\Domains\Mirror\Services\MirrorVersionSnapshot;
use App\Domains\Mirror\Services\RegistryClient\RegistryClientFactory;
use App\Domains\Repository\Contracts\Data\ComposerMetadataData;
use App\Domains\Repository\Contracts\Data\DistArchiveData;
use App\Domains\Repository\Contracts\Enums\RepositorySyncStatus;
use App\Domains\Repository\Contracts\Enums\SyncStatus;
use App\Models\Mirror;
use App\Models\MirrorSyncLog;
use App\Models\Package;
use App\Models\PackageVersion;
use Illuminate\Bus\Batch;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncMirrorJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $tries = 1;

    public int $uniqueFor = 300;

    public function __construct(
        public Mirror $mirror
    ) {}

    public function uniqueId(): string
    {
        return "sync-mirror-{$this->mirror->uuid}";
    }

    public function handle(
        CreateMirrorSyncLogAction $createMirrorSyncLogAction,
        RemoveStaleMirrorVersionsAction $removeStaleMirrorVersionsAction,
        ResolveMirrorReferenceTask $resolveMirrorReferenceTask,
    ): void {
        $syncLog = $createMirrorSyncLogAction->handle($this->mirror);

        event(new MirrorSyncStatusUpdated(
            organizationUuid: $this->mirror->organization_uuid,
            mirrorUuid: $this->mirror->uuid,
            syncStatus: RepositorySyncStatus::Pending,
            lastSyncedAt: $this->mirror->last_synced_at?->toISOString(),
        ));

        try {
            // On-demand packages can also be updated outside a batch and must
            // still read upstream in the version job.
            $snapshot = null;
            if (! $this->mirror->isOnDemand()) {
                DB::table('mirrors')->where('uuid', $this->mirror->uuid)->update(['current_sync_uuid' => $syncLog->uuid]);
                $snapshot = new MirrorVersionSnapshot($syncLog->uuid);
            }

            // Taken before upstream is read, so stale-version removal cannot
            // delete a release an on-demand refresh writes during this sync.
            $listedAt = now();

            $registryClient = RegistryClientFactory::make($this->mirror);

            // An on-demand mirror keeps the packages Composer asked for up to date.
            $availablePackages = $this->mirror->isOnDemand()
                ? $this->mirror->packages()->orderBy('name')->pluck('name')->all()
                : $registryClient->getAvailablePackages();

            if (empty($availablePackages)) {
                $this->completeSyncLogEmpty($syncLog);

                return;
            }

            // Collect all versions per package for stale removal and job dispatch.
            // A package whose metadata fails to load is left out, so its existing
            // versions are kept and the other packages still sync.
            $allPackageVersions = [];
            $failedPackageExceptions = [];
            foreach ($availablePackages as $packageName) {
                // Names and versions become directories on the dist disk, and the
                // registry is free to advertise anything.
                if (! ComposerMetadataData::isPathSafeName($packageName)) {
                    Log::warning('Skipping mirrored package with an unsafe name', [
                        'mirror' => $this->mirror->name,
                        'package' => $packageName,
                    ]);

                    continue;
                }

                try {
                    $allPackageVersions[$packageName] = array_filter(
                        $registryClient->getPackageVersions($packageName),
                        fn (int|string $version): bool => DistArchiveData::isPathSafeVersion((string) $version),
                        ARRAY_FILTER_USE_KEY,
                    );
                } catch (MirrorSyncException $e) {
                    $failedPackageExceptions[$packageName] = $e;

                    Log::warning('Mirror package metadata failed to load', [
                        'mirror' => $this->mirror->name,
                        'package' => $packageName,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if (empty($allPackageVersions) && ! empty($failedPackageExceptions)) {
                $syncLog->update([
                    'details' => [
                        'packages_found' => count($availablePackages),
                        'packages_failed' => array_keys($failedPackageExceptions),
                    ],
                ]);

                throw reset($failedPackageExceptions);
            }

            // A second discovery can finish first. Its unchanged releases
            // would have old timestamps and look stale to the earlier list.
            $staleVersionsRemoved = DB::transaction(function () use ($snapshot, $removeStaleMirrorVersionsAction, $allPackageVersions, $listedAt): ?int {
                if ($snapshot && ! $snapshot->isCurrent($this->mirror->uuid)) {
                    return null;
                }

                return $removeStaleMirrorVersionsAction->handle($this->mirror, $allPackageVersions, $listedAt);
            });

            if ($staleVersionsRemoved === null) {
                $syncLog->update([
                    'status' => SyncStatus::Success,
                    'completed_at' => now(),
                    'details' => ['superseded' => true],
                ]);

                return;
            }

            $totalVersions = array_sum(array_map('count', $allPackageVersions));

            $syncLog->update([
                'versions_removed' => $staleVersionsRemoved,
                'details' => [
                    'packages_found' => count($availablePackages),
                    'packages_failed' => array_keys($failedPackageExceptions),
                    'versions_found' => $totalVersions,
                    'stale_versions_removed' => $staleVersionsRemoved,
                ],
            ]);

            // Filter to only new/changed versions or versions missing dist archives
            $mirrorDist = $this->mirror->downloadsDistsDuringSync();
            $jobs = [];
            $skippedCount = 0;

            foreach ($allPackageVersions as $packageName => $versions) {
                $existingVersions = $this->getExistingVersions($packageName, $mirrorDist);

                foreach ($versions as $version => $composerJson) {
                    $version = (string) $version;
                    $reference = $resolveMirrorReferenceTask->handle($composerJson, $version);
                    $existing = $existingVersions[$version] ?? null;

                    if ($existing && $existing['reference'] === $reference && (! $mirrorDist || $existing['has_dist'])) {
                        $skippedCount++;

                        continue;
                    }

                    $snapshot?->store($packageName, $version, $composerJson);
                    $jobs[] = new SyncMirrorVersionJob(
                        $this->mirror,
                        $packageName,
                        $version,
                        $snapshot ? $syncLog->uuid : null,
                    );
                }
            }

            if ($skippedCount > 0) {
                $syncLog->update([
                    'versions_skipped' => $skippedCount,
                    'details' => array_merge($syncLog->details ?? [], [
                        'versions_skipped_unchanged' => $skippedCount,
                    ]),
                ]);
            }

            if (empty($jobs)) {
                $this->completeSyncLogEmpty($syncLog);

                return;
            }

            $syncLogUuid = $syncLog->uuid;
            $mirrorUuid = $this->mirror->uuid;

            $batch = Bus::batch($jobs)
                ->name("sync-mirror:{$this->mirror->uuid}")
                ->allowFailures()
                ->finally(function (Batch $batch) use ($syncLogUuid, $mirrorUuid) {
                    CompleteMirrorSyncBatchJob::dispatchSync(
                        $syncLogUuid,
                        $mirrorUuid,
                        $batch->id,
                    );
                })
                ->dispatch();

            $syncLog->update(['batch_id' => $batch->id]);

            Log::info('Mirror sync batch dispatched', [
                'mirror' => $this->mirror->name,
                'batch_id' => $batch->id,
                'total_jobs' => count($jobs),
            ]);
        } catch (Throwable $e) {
            $this->handleSyncFailure($syncLog, $e);

            throw $e;
        }
    }

    protected function completeSyncLogEmpty(MirrorSyncLog $syncLog): void
    {
        $syncLog->update([
            'status' => SyncStatus::Success,
            'completed_at' => now(),
        ]);

        $updated = Mirror::query()->whereKey($this->mirror->uuid)
            ->where(fn ($query) => $query->whereNull('current_sync_uuid')->orWhere('current_sync_uuid', $syncLog->uuid))
            ->update(['sync_status' => RepositorySyncStatus::Ok, 'last_synced_at' => now()]);

        if (! $updated) {
            return;
        }

        $this->mirror->refresh();

        event(new MirrorSyncStatusUpdated(
            organizationUuid: $this->mirror->organization_uuid,
            mirrorUuid: $this->mirror->uuid,
            syncStatus: RepositorySyncStatus::Ok,
            lastSyncedAt: $this->mirror->last_synced_at?->toISOString(),
        ));

        Log::info('Mirror sync completed (no packages)', [
            'mirror' => $this->mirror->name,
        ]);
    }

    protected function handleSyncFailure(MirrorSyncLog $syncLog, Throwable $e): void
    {
        $syncLog->update([
            'status' => SyncStatus::Failed,
            'completed_at' => now(),
            'error_message' => $e->getMessage(),
        ]);

        $updated = Mirror::query()->whereKey($this->mirror->uuid)
            ->where(fn ($query) => $query->whereNull('current_sync_uuid')->orWhere('current_sync_uuid', $syncLog->uuid))
            ->update(['sync_status' => RepositorySyncStatus::Failed]);

        if (! $updated) {
            return;
        }

        event(new MirrorSyncStatusUpdated(
            organizationUuid: $this->mirror->organization_uuid,
            mirrorUuid: $this->mirror->uuid,
            syncStatus: RepositorySyncStatus::Failed,
            lastSyncedAt: $this->mirror->last_synced_at?->toISOString(),
        ));

        Log::error('Mirror sync failed', [
            'mirror' => $this->mirror->name,
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
        ]);
    }

    /**
     * Get existing version references for a package to filter unchanged versions.
     *
     * @return array<string, array{reference: string|null, has_dist: bool}>
     */
    protected function getExistingVersions(string $packageName, bool $checkDist): array
    {
        $package = Package::query()
            ->where('organization_uuid', $this->mirror->organization_uuid)
            ->where('name', $packageName)
            ->first();

        if (! $package) {
            return [];
        }

        return PackageVersion::query()
            ->where('package_uuid', $package->uuid)
            ->get(['version', 'source_reference', 'dist_path'])
            ->keyBy('version')
            ->map(fn (PackageVersion $v) => [
                'reference' => $v->source_reference,
                'has_dist' => $v->dist_path !== null,
            ])
            ->all();
    }
}
