<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Activity\Actions\DispatchSecurityEventAction;
use App\Domains\Activity\Actions\RecordActivityTask;
use App\Domains\Activity\Contracts\Enums\ActivityType;
use App\Domains\Activity\Contracts\Enums\SecurityEventType;
use App\Domains\Package\Contracts\Data\PackageData;
use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Spatie\LaravelData\PaginatedDataCollection;

class PackageController extends ApiController
{
    public function __construct(
        protected PackageAccessResolverInterface $packageAccessResolver,
    ) {}

    /**
     * List packages.
     *
     * @return PaginatedDataCollection<array-key, PackageData>
     */
    public function index(Request $request, Organization $organization): PaginatedDataCollection
    {
        $this->authorize('view', $organization);

        $packages = $this->packageAccessResolver->visiblePackagesQuery($this->accessToken($request), $organization)
            ->with(['repository', 'mirror'])
            ->withCount('versions')
            ->withLatestStableVersion()
            ->orderBy('name')
            ->paginate($this->perPage($request))
            ->through(fn ($package) => PackageData::fromModel($package));

        return PackageData::collect($packages, PaginatedDataCollection::class);
    }

    /**
     * Get a package.
     */
    public function show(Request $request, Organization $organization, Package $package): PackageData
    {
        $this->authorize('view', $organization);
        $this->ensureVisible($request, $organization, $package);

        $package->load(['repository', 'mirror'])->loadCount('versions');

        return PackageData::fromModel($package);
    }

    /**
     * Delete a package with its versions and archives.
     */
    public function destroy(Request $request, Organization $organization, Package $package, RecordActivityTask $recordActivity, DispatchSecurityEventAction $dispatchSecurityEventAction): Response
    {
        $this->authorize('deleteRepository', $organization);
        $this->ensureVisible($request, $organization, $package);

        $recordActivity->handle(
            organization: $organization,
            type: ActivityType::PackageRemoved,
            subject: $package,
            actor: $request->user(),
            properties: ['name' => $package->name],
        );

        // Deleted through Eloquent to trigger dist file cleanup, and keyed by id
        // rather than offset: each() pages with OFFSET, so deleting as it goes
        // would skip versions and leave their archives behind.
        $package->versions()
            ->lazyById(100, 'uuid')
            ->each(fn (PackageVersion $version) => $version->delete());

        $package->delete();

        $dispatchSecurityEventAction->handle(
            type: SecurityEventType::PackageDeleted,
            organization: $organization,
            subject: $package,
            changes: ['before' => ['name' => $package->name]],
        );

        return response()->noContent();
    }

    private function ensureVisible(Request $request, Organization $organization, Package $package): void
    {
        abort_unless(
            $package->organization_uuid === $organization->uuid
                && $this->packageAccessResolver->canAccess($this->accessToken($request), $package),
            404,
        );
    }
}
