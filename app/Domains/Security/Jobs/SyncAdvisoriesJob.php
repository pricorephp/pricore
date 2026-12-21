<?php

namespace App\Domains\Security\Jobs;

use App\Domains\Security\Actions\SyncAdvisoriesAction;
use App\Domains\Security\Exceptions\AdvisorySyncException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncAdvisoriesJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function uniqueId(): string
    {
        return 'sync-advisories';
    }

    public function handle(SyncAdvisoriesAction $syncAdvisoriesAction): void
    {
        try {
            $syncAdvisoriesAction->handle();
        } catch (Throwable $e) {
            Log::error('Advisory sync failed', [
                'error' => $e->getMessage(),
            ]);

            throw new AdvisorySyncException(
                "Advisory sync failed: {$e->getMessage()}",
                previous: $e,
            );
        }
    }
}
