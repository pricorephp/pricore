<?php

namespace App\Domains\Mirror\Jobs;

use App\Domains\Mirror\Actions\DownloadMirrorDistAction;
use App\Domains\Mirror\Actions\FindOrCreateMirrorPackageAction;
use App\Domains\Mirror\Actions\SyncMirrorPackageVersionAction;
use App\Domains\Mirror\Contracts\Enums\SyncVersionResult;
use App\Domains\Mirror\Exceptions\MirrorDistDownloadException;
use App\Domains\Mirror\Services\MirrorVersionSnapshot;
use App\Domains\Mirror\Services\RegistryClient\RegistryClientFactory;
use App\Domains\Repository\Actions\RecordDistArchiveAction;
use App\Models\Mirror;
use App\Models\Package;
use App\Models\PackageVersion;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncMirrorVersionJob implements ShouldQueue
{
    use Batchable, Queueable;

    /**
     * Mirroring a dist archive downloads it, which can outlast the worker's
     * default timeout.
     */
    public int $timeout = 300;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [5, 30, 60];

    // Older queued jobs have no snapshot and still read upstream directly.
    public ?string $syncLogUuid = null;

    public function __construct(
        public Mirror $mirror,
        public string $packageName,
        public string $version,
        ?string $syncLogUuid = null,
    ) {
        $this->syncLogUuid = $syncLogUuid;
    }

    public function handle(
        FindOrCreateMirrorPackageAction $findOrCreateMirrorPackageAction,
        SyncMirrorPackageVersionAction $syncMirrorPackageVersionAction,
        DownloadMirrorDistAction $downloadMirrorDistAction,
        RecordDistArchiveAction $recordDistArchiveAction,
    ): void {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $snapshot = $this->syncLogUuid === null ? null : new MirrorVersionSnapshot($this->syncLogUuid);
        $composerJson = $snapshot?->get($this->packageName, $this->version);
        if ($composerJson === null) {
            if ($snapshot && ! $snapshot->isCurrent($this->mirror->uuid)) {
                $this->incrementCounter(SyncVersionResult::Skipped);

                return;
            }

            $versions = RegistryClientFactory::make($this->mirror)->getPackageVersions($this->packageName);
            $composerJson = $versions[$this->version] ?? null;
        }

        if (! $composerJson) {
            $this->incrementCounter(SyncVersionResult::Skipped);

            return;
        }

        [$package, $result] = DB::transaction(function () use ($snapshot, $findOrCreateMirrorPackageAction, $syncMirrorPackageVersionAction, $composerJson) {
            if ($snapshot && ! $snapshot->isCurrent($this->mirror->uuid)) {
                return [null, SyncVersionResult::Skipped];
            }

            $package = $findOrCreateMirrorPackageAction->handle($this->mirror, $this->packageName);
            if (! $package || $package->mirror_uuid !== $this->mirror->uuid) {
                return [null, SyncVersionResult::Skipped];
            }

            return [$package, $syncMirrorPackageVersionAction->handle($package, $this->version, $composerJson)];
        });

        $this->incrementCounter($result);

        if ($package && $this->mirror->downloadsDistsDuringSync()) {
            $this->mirrorDist($downloadMirrorDistAction, $recordDistArchiveAction, $package, $snapshot);
        }
    }

    protected function mirrorDist(
        DownloadMirrorDistAction $downloadMirrorDistAction,
        RecordDistArchiveAction $recordDistArchiveAction,
        Package $package,
        ?MirrorVersionSnapshot $snapshot,
    ): void {
        $packageVersion = PackageVersion::query()
            ->where('package_uuid', $package->uuid)
            ->where('version', $this->version)
            ->first();

        if (! $packageVersion || ! $packageVersion->source_reference) {
            return;
        }

        // Ask whether we hold an archive for the reference we are serving now,
        // not merely whether we hold one at all: a dev version whose upstream
        // reference moved needs re-downloading.
        $alreadyMirrored = $packageVersion->archives()
            ->where('source_reference', $packageVersion->source_reference)
            ->exists();

        if ($alreadyMirrored) {
            return;
        }

        try {
            $organizationSlug = $this->mirror->organization->slug;

            $dist = $downloadMirrorDistAction->handle(
                $this->mirror,
                $packageVersion,
                $package,
                $organizationSlug,
            );

            if (! $dist) {
                return;
            }

            // The upstream reference may have moved during the download.
            DB::transaction(function () use ($snapshot, $recordDistArchiveAction, $packageVersion, $dist, $organizationSlug) {
                if ((! $snapshot || $snapshot->isCurrent($this->mirror->uuid)) && PackageVersion::query()->whereKey($packageVersion->uuid)
                    ->lockForUpdate()->value('source_reference') === $packageVersion->source_reference) {
                    $recordDistArchiveAction->handle($packageVersion, $dist, $organizationSlug);
                }
            });
        } catch (MirrorDistDownloadException $e) {
            $this->incrementCounter(SyncVersionResult::DistFailed);

            Cache::put(
                "sync-batch:{$this->batch()?->id}:dist_error",
                $e->getMessage(),
                now()->addHour(),
            );
        } catch (Throwable $e) {
            Log::warning('Failed to mirror dist archive', [
                'mirror' => $this->mirror->name,
                'package' => $package->name,
                'version' => $this->version,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function incrementCounter(SyncVersionResult $result): void
    {
        $batch = $this->batch();

        if (! $batch) {
            return;
        }

        $key = "sync-batch:{$batch->id}:{$result->value}";
        $ttl = now()->addHours(2);

        if (Cache::has($key)) {
            Cache::increment($key);
        } else {
            Cache::put($key, 1, $ttl);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('SyncMirrorVersionJob failed permanently', [
            'mirror' => $this->mirror->name ?? 'unknown',
            'mirror_uuid' => $this->mirror->uuid ?? 'unknown',
            'package' => $this->packageName,
            'version' => $this->version,
            'error' => $exception?->getMessage() ?? 'No exception provided',
        ]);

        $this->incrementCounter(SyncVersionResult::Failed);
    }
}
