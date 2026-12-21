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
     * Pass $packagesQuery to narrow it to some of the organization's packages.
     *
     * @param  Builder<Package>|null  $packagesQuery
     * @return Builder<PackageVersion>
     */
    public function handle(Organization $organization, ?Builder $packagesQuery = null, bool $forAdvisoryJoin = false): Builder
    {
        $packageUuids = ($packagesQuery ?? Package::query()->where('packages.organization_uuid', $organization->uuid))
            ->select('packages.uuid');

        $ownPackageUuids = (clone $packageUuids)->whereNull('packages.mirror_uuid');

        /** @var Connection $connection */
        $connection = (new PackageVersion)->getConnection();
        // For sparse matches SQLite otherwise ranks every version in the
        // organization. Filter packages first, but include safe releases when
        // picking the newest version of each candidate.
        if ($forAdvisoryJoin && $connection->getDriverName() === 'sqlite') {
            $candidates = $packageUuids->whereHas('advisoryMatches');
            $latest = (clone $candidates)->select([])->selectSub(
                PackageVersion::query()->select('uuid')
                    ->whereColumn('package_uuid', 'packages.uuid')
                    ->stable()->orderBySemanticVersion()->limit(1),
                'uuid',
            );

            return PackageVersion::query()->select('uuid')
                ->whereIn('package_uuid', $candidates->whereNull('packages.mirror_uuid'))
                ->dev()
                ->union(DB::query()->fromSub($latest, 'latest')->select('uuid')->whereNotNull('uuid'));
        }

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
