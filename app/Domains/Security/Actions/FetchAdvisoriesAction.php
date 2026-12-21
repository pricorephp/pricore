<?php

namespace App\Domains\Security\Actions;

use App\Domains\Security\Contracts\Data\AdvisorySyncResultData;
use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use App\Domains\Security\Exceptions\AdvisorySyncException;
use App\Domains\Security\Services\PackagistAdvisoryClient;
use App\Models\AdvisorySyncMetadata;
use App\Models\SecurityAdvisory;
use Illuminate\Support\Facades\Log;
use Throwable;

class FetchAdvisoriesAction
{
    private const int FULL_SYNC_INTERVAL_HOURS = 24;

    private const int OVERLAP_MINUTES = 10;

    public function __construct(
        protected PackagistAdvisoryClient $packagistAdvisoryClient,
    ) {}

    /**
     * Bring the stored advisories in line with Packagist. Most runs only ask
     * for changes, but withdrawn advisories disappear from the feed without a
     * trace, so once a day everything is fetched and compared.
     *
     * @throws Throwable when the feed could not be fetched or stored
     */
    public function handle(): AdvisorySyncResultData
    {
        $syncMetadata = AdvisorySyncMetadata::firstOrCreate([], [
            'advisories_count' => 0,
        ]);

        try {
            return $this->sync($syncMetadata);
        } catch (Throwable $exception) {
            $syncMetadata->update(['last_failed_at' => now()]);

            throw $exception;
        }
    }

    protected function sync(AdvisorySyncMetadata $syncMetadata): AdvisorySyncResultData
    {
        $startedAt = now();
        $isFullSync = ! $syncMetadata->last_updated_since
            || ! $syncMetadata->last_full_sync_at
            || $syncMetadata->last_full_sync_at->lte($startedAt->copy()->subHours(self::FULL_SYNC_INTERVAL_HOURS));

        // Read before fetching, so an advisory stored meanwhile is not taken
        // for one that upstream withdrew.
        $storedIds = $isFullSync ? SecurityAdvisory::pluck('advisory_id')->all() : [];

        $advisories = $isFullSync
            ? $this->packagistAdvisoryClient->fetchAll()
            : $this->packagistAdvisoryClient->fetchUpdatedSince((int) $syncMetadata->last_updated_since);

        $withdrawnIds = $isFullSync ? $this->withdrawnIds($storedIds, $advisories) : [];

        $added = 0;
        $updated = 0;

        foreach ($advisories as $packageName => $packageAdvisories) {
            foreach ($packageAdvisories as $advisoryData) {
                $advisory = $this->upsertAdvisory($packageName, $advisoryData);

                if ($advisory?->wasRecentlyCreated) {
                    $added++;
                } elseif ($advisory?->wasChanged()) {
                    $updated++;
                }
            }
        }

        foreach (array_chunk($withdrawnIds, 500) as $chunk) {
            SecurityAdvisory::whereIn('advisory_id', $chunk)->delete();
        }

        $advisorySyncResultData = new AdvisorySyncResultData(
            advisoriesAdded: $added,
            advisoriesUpdated: $updated,
            advisoriesRemoved: count($withdrawnIds),
        );

        $syncMetadata->update([
            'last_synced_at' => now(),
            'last_full_sync_at' => $isFullSync ? $startedAt : $syncMetadata->last_full_sync_at,
            'last_failed_at' => null,
            // Overlap with this run, so advisories published while it was
            // busy, or shortly before by a server whose clock is behind, are
            // not missed. Unchanged advisories are not counted as updates.
            'last_updated_since' => $startedAt->copy()->subMinutes(self::OVERLAP_MINUTES)->timestamp,
            'advisories_count' => SecurityAdvisory::count(),
            // Kept until the scans are queued, so stored advisories are never
            // left unmatched.
            'scan_pending' => $syncMetadata->scan_pending || $advisorySyncResultData->requiresScan(),
        ]);

        Log::info('Advisory sync completed', [
            'full_sync' => $isFullSync,
            'advisories_added' => $added,
            'advisories_updated' => $updated,
            'advisories_removed' => count($withdrawnIds),
        ]);

        return $advisorySyncResultData;
    }

    /**
     * @param  array<int, string>  $storedIds
     * @param  array<string, array<int, array<string, mixed>>>  $advisories
     * @return array<int, string>
     */
    protected function withdrawnIds(array $storedIds, array $advisories): array
    {
        $upstreamIds = [];

        foreach ($advisories as $packageAdvisories) {
            foreach ($packageAdvisories as $advisoryData) {
                $upstreamIds[$advisoryData['advisoryId'] ?? ''] = true;
            }
        }

        $withdrawnIds = array_values(array_filter($storedIds, fn (string $id) => ! isset($upstreamIds[$id])));

        // Advisories are withdrawn a few at a time. Losing most of them means
        // the feed is incomplete, and deleting them would hide real findings.
        if (count($withdrawnIds) > count($storedIds) / 2) {
            throw new AdvisorySyncException(sprintf(
                'The Packagist feed lacks %d of %d stored advisories, so it looks incomplete',
                count($withdrawnIds),
                count($storedIds),
            ));
        }

        return $withdrawnIds;
    }

    /**
     * @param  array<string, mixed>  $advisoryData
     */
    protected function upsertAdvisory(string $packageName, array $advisoryData): ?SecurityAdvisory
    {
        $advisoryId = $advisoryData['advisoryId'] ?? '';

        if (empty($advisoryId)) {
            return null;
        }

        $severity = AdvisorySeverity::tryFrom($advisoryData['severity'] ?? '') ?? AdvisorySeverity::Unknown;

        return SecurityAdvisory::updateOrCreate(
            ['advisory_id' => $advisoryId],
            [
                'package_name' => $packageName,
                'title' => $advisoryData['title'] ?? '',
                'link' => $advisoryData['link'] ?? null,
                'cve' => $advisoryData['cve'] ?? null,
                'affected_versions' => $advisoryData['affectedVersions'] ?? '',
                'severity' => $severity,
                'sources' => $advisoryData['sources'] ?? null,
                'reported_at' => $advisoryData['reportedAt'] ?? null,
                'composer_repository' => $advisoryData['composerRepository'] ?? null,
            ],
        );
    }
}
