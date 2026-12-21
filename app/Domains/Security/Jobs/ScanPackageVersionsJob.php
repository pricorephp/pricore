<?php

namespace App\Domains\Security\Jobs;

use App\Domains\Activity\Actions\RecordActivityTask;
use App\Domains\Activity\Contracts\Enums\ActivityType;
use App\Domains\Security\Actions\CollectRelevantPackageVersionUuidsAction;
use App\Domains\Security\Actions\MatchAdvisoriesForPackageAction;
use App\Models\Mirror;
use App\Models\Package;
use App\Models\Repository;
use App\Models\SecurityAdvisoryMatch;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class ScanPackageVersionsJob implements ShouldQueue
{
    use Batchable, Queueable;

    public int $timeout = 120;

    public int $tries = 3;

    public int $backoff = 60;

    // Already queued jobs predate the incremental flag and must scan every version.
    public bool $pendingOnly = false;

    public function __construct(
        public Package $package,
        bool $pendingOnly = false,
    ) {
        $this->pendingOnly = $pendingOnly;
    }

    public static function dispatchPending(Repository|Mirror $source): void
    {
        if (! $source->organization()->where('security_audits_enabled', true)->exists()) {
            return;
        }

        // Include pending work from earlier failed batches, irrespective of how
        // many versions the current batch counted as added or updated.
        $packages = $source->packages()
            ->whereHas('versions', fn (Builder $query) => $query->whereNotNull('pending_scan_uuid'))
            ->lazyById(100, 'uuid');

        foreach ($packages as $package) {
            static::dispatch($package, true);
        }
    }

    /**
     * Full scans include every version so the package page shows advisories for old
     * versions too, but only findings that need action in the versions the
     * security overview considers are reported: old releases of mirrored packages
     * would otherwise flood the activity log and admins' inboxes.
     */
    public function handle(
        MatchAdvisoriesForPackageAction $matchAdvisoriesForPackageAction,
        CollectRelevantPackageVersionUuidsAction $collectRelevantPackageVersionUuidsAction,
        RecordActivityTask $recordActivityTask,
    ): void {
        $organization = $this->package->organization;

        if (! $organization?->security_audits_enabled) {
            return;
        }

        // Stored timestamps have no fractions of a second.
        $startedAt = now()->startOfSecond();

        $matchAdvisoriesForPackageAction->handle($this->package, $this->pendingOnly);

        $newFindings = SecurityAdvisoryMatch::query()
            ->actionable()
            ->whereIn('package_version_uuid', $collectRelevantPackageVersionUuidsAction->handle($this->package))
            ->whereNull('notified_at')
            // Includes matches that were avoidable before
            ->where('updated_at', '>=', $startedAt)
            ->get(['security_advisory_uuid', 'dependency_name'])
            ->unique(fn (SecurityAdvisoryMatch $match) => $match->security_advisory_uuid.strtolower($match->dependency_name ?? ''))
            ->count();

        if ($newFindings === 0) {
            return;
        }

        Log::info('Security scan found new advisory matches', [
            'package' => $this->package->name,
            'matches_created' => $newFindings,
        ]);

        $recordActivityTask->handle(
            organization: $organization,
            type: ActivityType::VulnerabilitiesDetected,
            subject: $this->package,
            properties: [
                'name' => $this->package->name,
                'matches_created' => $newFindings,
            ],
        );

        if ($organization->security_notifications_enabled) {
            SendVulnerabilityNotificationJob::schedule($organization);
        }
    }
}
