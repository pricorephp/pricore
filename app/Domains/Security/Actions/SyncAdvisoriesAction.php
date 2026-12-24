<?php

namespace App\Domains\Security\Actions;

use App\Domains\Project\Jobs\AssessProjectJob;
use App\Domains\Security\Contracts\Data\AdvisorySyncResultData;
use App\Domains\Security\Jobs\ScanPackageVersionsJob;
use App\Models\AdvisorySyncMetadata;
use App\Models\Package;
use App\Models\Project;

class SyncAdvisoriesAction
{
    public function __construct(
        protected FetchAdvisoriesAction $fetchAdvisoriesAction,
    ) {}

    /**
     * Fetch advisories and queue scans when they changed, or when an earlier
     * fetch stored changes without its scans being queued.
     */
    public function handle(): AdvisorySyncResultData
    {
        $advisorySyncResultData = $this->fetchAdvisoriesAction->handle();

        if (AdvisorySyncMetadata::where('scan_pending', true)->exists()) {
            // Scan packages belonging to active organizations with auditing enabled.
            Package::whereRelation('organization', 'security_audits_enabled', true)
                ->lazyById(100, 'uuid')
                ->each(fn (Package $package) => ScanPackageVersionsJob::dispatch($package));

            Project::whereRelation('organization', 'security_audits_enabled', true)
                ->lazyById(100, 'uuid')
                ->each(fn (Project $project) => AssessProjectJob::dispatch($project));

            AdvisorySyncMetadata::query()->update(['scan_pending' => false]);
        }

        return $advisorySyncResultData;
    }
}
