<?php

namespace App\Domains\Security\Actions;

use App\Domains\Activity\Actions\DispatchSecurityEventAction;
use App\Domains\Activity\Contracts\Enums\SecurityEventType;
use App\Domains\Security\Contracts\Enums\DismissalReason;
use App\Models\Package;
use App\Models\SecurityAdvisory;
use App\Models\SecurityDismissal;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class DismissAdvisoriesAction
{
    public function __construct(
        protected DispatchSecurityEventAction $dispatchSecurityEventAction,
    ) {}

    /**
     * @param  array<int, string>  $advisoryUuids
     */
    public function handle(
        Package $package,
        ?string $dependencyName,
        array $advisoryUuids,
        DismissalReason $reason,
        ?string $note,
        ?CarbonInterface $expiresAt,
        User $user,
    ): void {
        $dependencyName = strtolower($dependencyName ?? '');

        DB::transaction(function () use ($package, $dependencyName, $advisoryUuids, $reason, $note, $expiresAt, $user) {
            foreach ($advisoryUuids as $advisoryUuid) {
                SecurityDismissal::updateOrCreate(
                    ['package_uuid' => $package->uuid, 'security_advisory_uuid' => $advisoryUuid, 'dependency_name' => $dependencyName],
                    ['reason' => $reason, 'note' => $note, 'expires_at' => $expiresAt, 'dismissed_by_uuid' => $user->uuid],
                );
            }
        });

        $this->dispatchSecurityEventAction->handle(
            type: SecurityEventType::VulnerabilitiesDismissed,
            organization: $package->organization,
            subject: $package,
            changes: ['after' => [
                'package' => $package->name,
                'dependency' => $dependencyName ?: null,
                'advisories' => SecurityAdvisory::whereIn('uuid', $advisoryUuids)->orderBy('advisory_id')->pluck('advisory_id')->all(),
                'reason' => $reason->value,
                'note' => $note,
                'expires_at' => $expiresAt?->toIso8601String(),
            ]],
            actor: $user,
        );
    }
}
