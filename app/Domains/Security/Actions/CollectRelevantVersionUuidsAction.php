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
     * Latest stable version per package (what's in production) plus the dev
     * versions (active branches) of the organization's own packages, as a
     * query to join as a derived table: mirrored packages can bring tens of
     * thousands of versions, too many to load. Dev branches of mirrored
     * packages are upstream's, not the team's, so they don't count.
     *
     * Join it with joinSub() rather than filtering with whereIn(): MySQL
     * won't start from an IN subquery with a UNION, so it would read every
     * advisory match and its version row first.
     *
     * @return Builder<PackageVersion>
     */
    public function handle(Organization $organization): Builder
    {
        $packageUuids = Package::query()
            ->select('uuid')
            ->where('organization_uuid', $organization->uuid);

        $ownPackageUuids = (clone $packageUuids)->whereNull('mirror_uuid');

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
            ->whereIn('package_uuid', $ownPackageUuids)
            ->dev()
            ->union($latestStableVersions);
    }
}
