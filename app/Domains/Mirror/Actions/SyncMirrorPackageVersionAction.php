<?php

namespace App\Domains\Mirror\Actions;

use App\Domains\Mirror\Contracts\Enums\SyncVersionResult;
use App\Domains\Repository\Actions\DetachDistArchivesTask;
use App\Models\Package;
use App\Models\PackageVersion;
use Composer\Semver\VersionParser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SyncMirrorPackageVersionAction
{
    public function __construct(
        protected DetachDistArchivesTask $detachDistArchivesTask,
        protected ResolveMirrorReferenceTask $resolveMirrorReferenceTask,
    ) {}

    /**
     * @param  array<string, mixed>  $composerJson
     */
    public function handle(
        Package $package,
        string $version,
        array $composerJson,
    ): SyncVersionResult {
        $normalizedVersion = $this->normalizeVersion($version);
        $sourceReference = $this->resolveMirrorReferenceTask->handle($composerJson, $version);

        $existingVersion = PackageVersion::query()
            ->where('package_uuid', $package->uuid)
            ->where('version', $version)
            ->first();

        if ($existingVersion) {
            if ($existingVersion->source_reference === $sourceReference) {
                return SyncVersionResult::Skipped;
            }

            DB::transaction(function () use ($existingVersion, $normalizedVersion, $composerJson, $sourceReference) {
                // Release the archive built for the old reference before moving,
                // so the stale dist is never advertised under the new one.
                $this->detachDistArchivesTask->handle($existingVersion);

                $existingVersion->update([
                    'normalized_version' => $normalizedVersion,
                    'composer_json' => $composerJson,
                    'source_url' => $composerJson['source']['url'] ?? null,
                    'source_reference' => $sourceReference,
                    'released_at' => isset($composerJson['time']) ? $composerJson['time'] : null,
                    'published_at' => $this->publishedAt($composerJson) ?? now(),
                ]);
            });

            return SyncVersionResult::Updated;
        }

        PackageVersion::create([
            'package_uuid' => $package->uuid,
            'version' => $version,
            'normalized_version' => $normalizedVersion,
            'composer_json' => $composerJson,
            'source_url' => $composerJson['source']['url'] ?? null,
            'source_reference' => $sourceReference,
            'released_at' => isset($composerJson['time']) ? $composerJson['time'] : now(),
            // Versions that were there before the package was mirrored are not
            // new, so without a publication date the author's has to do.
            'published_at' => $this->publishedAt($composerJson)
                ?? ($this->isFirstImport($package) ? $this->parseDate($composerJson['time'] ?? null) : null)
                ?? now(),
        ]);

        return SyncVersionResult::Added;
    }

    /**
     * @param  array<string, mixed>  $composerJson
     */
    protected function publishedAt(array $composerJson): ?Carbon
    {
        return $this->parseDate($composerJson['published-time'] ?? null);
    }

    protected function isFirstImport(Package $package): bool
    {
        return $package->wasRecentlyCreated || $package->mirror?->last_synced_at === null;
    }

    protected function parseDate(mixed $date): ?Carbon
    {
        return is_string($date) && strtotime($date) !== false ? Carbon::parse($date) : null;
    }

    protected function normalizeVersion(string $version): string
    {
        try {
            return (new VersionParser)->normalize($version);
        } catch (\Throwable $e) {
            Log::warning('Failed to normalize version', [
                'version' => $version,
                'error' => $e->getMessage(),
            ]);

            return $version;
        }
    }
}
