<?php

namespace App\Domains\Security\Jobs;

use App\Domains\Activity\Actions\RecordActivityTask;
use App\Domains\Activity\Contracts\Enums\ActivityType;
use App\Domains\Security\Actions\CollectRelevantPackageVersionUuidsAction;
use App\Domains\Security\Actions\MatchAdvisoriesForPackageAction;
use App\Models\Package;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class ScanPackageVersionsJob implements ShouldQueue
{
    use Batchable, Queueable;

    public int $timeout = 120;

    public int $tries = 1;

    public function __construct(
        public Package $package,
    ) {}

    /**
     * Every version is matched, so the package page shows advisories for old
     * versions too, but only new matches on the versions the security
     * overview considers are reported: old releases of mirrored packages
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

        $matchesCreated = $matchAdvisoriesForPackageAction->handle($this->package);

        if ($matchesCreated === []) {
            return;
        }

        $relevantMatchesCreated = array_sum(array_intersect_key(
            $matchesCreated,
            array_flip($collectRelevantPackageVersionUuidsAction->handle($this->package)),
        ));

        if ($relevantMatchesCreated === 0) {
            return;
        }

        Log::info('Security scan found new advisory matches', [
            'package' => $this->package->name,
            'matches_created' => $relevantMatchesCreated,
        ]);

        $recordActivityTask->handle(
            organization: $organization,
            type: ActivityType::VulnerabilitiesDetected,
            subject: $this->package,
            properties: [
                'name' => $this->package->name,
                'matches_created' => $relevantMatchesCreated,
            ],
        );

        if ($organization->security_notifications_enabled) {
            SendVulnerabilityNotificationJob::schedule($organization);
        }
    }
}
