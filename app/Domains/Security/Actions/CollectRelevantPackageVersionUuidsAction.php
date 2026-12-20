<?php

namespace App\Domains\Security\Actions;

use App\Models\Package;

class CollectRelevantPackageVersionUuidsAction
{
    /**
     * The versions of one package that CollectRelevantVersionUuidsAction
     * considers: its latest stable version plus all dev versions.
     *
     * @return array<int, string>
     */
    public function handle(Package $package): array
    {
        $latestStableUuid = $package->versions()
            ->stable()
            ->orderBySemanticVersion('desc')
            ->value('uuid');

        return $package->versions()
            ->dev()
            ->pluck('uuid')
            ->when($latestStableUuid, fn ($uuids) => $uuids->push($latestStableUuid))
            ->all();
    }
}
