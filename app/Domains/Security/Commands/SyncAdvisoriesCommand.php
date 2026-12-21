<?php

namespace App\Domains\Security\Commands;

use App\Domains\Security\Actions\SyncAdvisoriesAction;
use App\Domains\Security\Jobs\SyncAdvisoriesJob;
use Illuminate\Console\Command;

class SyncAdvisoriesCommand extends Command
{
    protected $signature = 'security:sync-advisories {--sync : Fetch advisories synchronously instead of dispatching a job; scans are still queued}';

    protected $description = 'Sync security advisories from Packagist';

    public function handle(SyncAdvisoriesAction $syncAdvisoriesAction): int
    {
        if ($this->option('sync')) {
            $this->info('Syncing advisories synchronously...');

            $syncResultData = $syncAdvisoriesAction->handle();

            $this->info("Done. Added: {$syncResultData->advisoriesAdded}, Updated: {$syncResultData->advisoriesUpdated}, Removed: {$syncResultData->advisoriesRemoved}");

            return self::SUCCESS;
        }

        SyncAdvisoriesJob::dispatch();

        $this->info('Advisory sync job dispatched.');

        return self::SUCCESS;
    }
}
