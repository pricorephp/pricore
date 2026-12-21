<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Activity\Actions\DispatchSecurityEventAction;
use App\Domains\Activity\Contracts\Enums\SecurityEventType;
use App\Domains\Package\Contracts\Data\PackageVersionData;
use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Spatie\LaravelData\PaginatedDataCollection;

class PackageVersionController extends ApiController
{
    public function __construct(
        protected PackageAccessResolverInterface $packageAccessResolver,
    ) {}

    /**
     * List the versions of a package.
     *
     * @return PaginatedDataCollection<array-key, PackageVersionData>
     */
    public function index(Request $request, Organization $organization, Package $package): PaginatedDataCollection
    {
        $this->authorize('view', $organization);
        $this->ensurePackageVisible($request, $organization, $package);

        $provider = $package->repository?->provider;
        $repoIdentifier = $package->repository?->repo_identifier;

        $versions = $package->versions()
            ->with(['advisoryMatches' => fn (HasMany $matches) => $matches->withDismissed()->with('advisory')])
            ->orderBySemanticVersion('desc')
            ->paginate($this->perPage($request))
            ->through(fn ($version) => PackageVersionData::fromModel($version, $provider, $repoIdentifier));

        return PackageVersionData::collect($versions, PaginatedDataCollection::class);
    }

    /**
     * Delete a package version.
     */
    public function destroy(Request $request, Organization $organization, Package $package, PackageVersion $version, DispatchSecurityEventAction $dispatchSecurityEventAction): Response
    {
        $this->authorize('deleteRepository', $organization);
        $this->ensurePackageVisible($request, $organization, $package);

        abort_unless($version->package_uuid === $package->uuid, 404);

        // Triggers dist file cleanup via the model's deleting event.
        $version->delete();

        $dispatchSecurityEventAction->handle(
            type: SecurityEventType::PackageVersionDeleted,
            organization: $organization,
            subject: $version,
            changes: ['before' => ['package' => $package->name, 'version' => $version->version]],
        );

        return response()->noContent();
    }

    private function ensurePackageVisible(Request $request, Organization $organization, Package $package): void
    {
        abort_unless(
            $package->organization_uuid === $organization->uuid
                && $this->packageAccessResolver->canAccess($this->accessToken($request), $package),
            404,
        );
    }
}
