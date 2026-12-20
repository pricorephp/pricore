<?php

namespace App\Domains\Security\Actions;

use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class CollectRelevantVersionUuidsAction
{
    /**
     * Latest stable version per package (what's in production) plus all dev
     * versions (active branches), as a subquery for whereIn(): mirrored
     * packages can bring tens of thousands of versions, too many to load.
     *
     * @return Builder<PackageVersion>
     */
    public function handle(Organization $organization): Builder
    {
        $packageUuids = Package::query()
            ->select('uuid')
            ->where('organization_uuid', $organization->uuid);

        /** @var Connection $connection */
        $connection = (new PackageVersion)->getConnection();
        $order = PackageVersion::semanticVersionOrderSql($connection->getDriverName());

        $rankedStableVersions = PackageVersion::query()
            ->select('uuid')
            ->selectRaw("ROW_NUMBER() OVER (PARTITION BY package_uuid ORDER BY {$order}) as version_rank") // @phpstan-ignore argument.type
            ->whereIn('package_uuid', $packageUuids)
            ->stable();

        $latestStableVersions = DB::query()
            ->fromSub($rankedStableVersions, 'ranked_versions')
            ->select('uuid')
            ->where('version_rank', 1);

        return PackageVersion::query()
            ->select('uuid')
            ->whereIn('package_uuid', $packageUuids)
            ->where(fn (Builder $query) => $query
                ->dev()
                ->orWhereIn('uuid', $latestStableVersions));
    }
}
