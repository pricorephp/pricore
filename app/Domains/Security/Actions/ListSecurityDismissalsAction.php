<?php

namespace App\Domains\Security\Actions;

use App\Domains\Security\Contracts\Data\SecurityDismissalData;
use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use App\Models\Package;
use App\Models\SecurityDismissal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ListSecurityDismissalsAction
{
    /**
     * @param  Builder<Package>  $packagesQuery
     * @return array<int, SecurityDismissalData>
     */
    public function handle(Builder $packagesQuery, ?AdvisorySeverity $severity = null): array
    {
        return SecurityDismissal::query()
            ->active()
            ->whereIn('package_uuid', (clone $packagesQuery)->select('packages.uuid'))
            ->when($severity, fn (Builder $query, AdvisorySeverity $severity) => $query
                ->whereHas('advisory', fn (Builder $advisories) => $advisories->where('severity', $severity)))
            ->with(['package:uuid,name', 'advisory:uuid,title', 'dismissedBy:uuid,name'])
            ->latest('updated_at')
            ->get()
            ->groupBy(fn (SecurityDismissal $dismissal) => implode('|', [
                $dismissal->package_uuid,
                $dismissal->dependency_name,
                $dismissal->dismissed_by_uuid,
                $dismissal->reason->value,
                $dismissal->updated_at->getTimestamp(),
            ]))
            ->map(function (Collection $dismissals): SecurityDismissalData {
                $dismissal = $dismissals->firstOrFail();

                return new SecurityDismissalData(
                    uuids: $dismissals->pluck('uuid')->all(),
                    packageUuid: $dismissal->package_uuid,
                    packageName: $dismissal->package->name,
                    dependencyName: $dismissal->dependency_name ?: null,
                    advisoryTitles: $dismissals->pluck('advisory.title')->all(),
                    reasonLabel: $dismissal->reason->label(),
                    note: $dismissal->note,
                    dismissedBy: $dismissal->dismissedBy?->name,
                    dismissedAt: $dismissal->updated_at->toISOString() ?? '',
                    expiresAt: $dismissal->expires_at?->toISOString(),
                );
            })
            ->values()
            ->all();
    }
}
