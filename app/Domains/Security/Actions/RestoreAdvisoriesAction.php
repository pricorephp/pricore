<?php

namespace App\Domains\Security\Actions;

use App\Domains\Activity\Actions\DispatchSecurityEventAction;
use App\Domains\Activity\Contracts\Enums\SecurityEventType;
use App\Models\SecurityDismissal;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

class RestoreAdvisoriesAction
{
    public function __construct(
        protected DispatchSecurityEventAction $dispatchSecurityEventAction,
    ) {}

    /**
     * @param  Collection<int, SecurityDismissal>  $dismissals
     */
    public function handle(Collection $dismissals, User $user): void
    {
        $dismissals->load(['package.organization', 'advisory']);

        SecurityDismissal::whereKey($dismissals->modelKeys())->delete();

        foreach ($dismissals->groupBy('package_uuid') as $packageDismissals) {
            $package = $packageDismissals->firstOrFail()->package;

            $this->dispatchSecurityEventAction->handle(
                type: SecurityEventType::VulnerabilitiesRestored,
                organization: $package->organization,
                subject: $package,
                changes: ['before' => [
                    'package' => $package->name,
                    'advisories' => $packageDismissals->pluck('advisory.advisory_id')->sort()->values()->all(),
                ]],
                actor: $user,
            );
        }
    }
}
