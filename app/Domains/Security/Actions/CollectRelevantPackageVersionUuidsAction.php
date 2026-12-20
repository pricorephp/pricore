<?php

namespace App\Domains\Security\Actions;

use App\Models\Package;

class CollectRelevantPackageVersionUuidsAction
{
    /**
     * The versions of one package that CollectRelevantVersionUuidsAction
     * considers: its latest stable version, plus its dev versions unless it
     * is mirrored.
     *
     * @return array<int, string>
     */
    public function handle(Package $package): array
    {
        $latestStableUuid = $package->versions()
            ->stable()
            ->orderBySemanticVersion('desc')
            ->value('uuid');

        $devVersionUuids = $package->mirror_uuid === null
            ? $package->versions()->dev()->pluck('uuid')
            : collect();

        return $devVersionUuids
            ->when($latestStableUuid, fn ($uuids) => $uuids->push($latestStableUuid))
            ->all();
    }
}
