<?php

namespace App\Domains\Package\Http\Controllers;

use App\Domains\Activity\Actions\DispatchSecurityEventAction;
use App\Domains\Activity\Actions\RecordActivityTask;
use App\Domains\Activity\Contracts\Enums\ActivityType;
use App\Domains\Activity\Contracts\Enums\SecurityEventType;
use App\Domains\Organization\Contracts\Data\OrganizationData;
use App\Domains\Package\Actions\BuildPackageDownloadStatsAction;
use App\Domains\Package\Actions\BuildPackageFacetsAction;
use App\Domains\Package\Actions\BuildVersionDownloadStatsAction;
use App\Domains\Package\Actions\FilterPackagesAction;
use App\Domains\Package\Actions\RecordPackageViewTask;
use App\Domains\Package\Contracts\Data\PackageData;
use App\Domains\Package\Contracts\Data\PackageFiltersData;
use App\Domains\Package\Contracts\Data\PackageVersionData;
use App\Domains\Package\Contracts\Data\PackageVersionDetailData;
use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Domains\Project\Actions\ListPackageUsagesAction;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class PackageController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected BuildPackageDownloadStatsAction $downloadStats,
        protected BuildVersionDownloadStatsAction $versionDownloadStats,
        protected RecordPackageViewTask $recordPackageView,
        protected RecordActivityTask $recordActivityTask,
        protected FilterPackagesAction $filterPackagesAction,
        protected BuildPackageFacetsAction $buildPackageFacetsAction,
        protected PackageAccessResolverInterface $packageAccessResolver,
    ) {}

    public function index(Request $request, Organization $organization): Response
    {
        $this->authorize('view', $organization);

        $packageFiltersData = PackageFiltersData::fromRequest($request);

        $packages = $this->filterPackagesAction->handle($organization, $packageFiltersData, $request->user())
            ->with(['repository', 'mirror'])
            ->withCount('versions')
            ->withLatestStableVersion()
            ->orderByRaw('mirror_uuid is not null')
            ->orderBy('name')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (Package $package) => PackageData::fromModel($package));

        return Inertia::render('organizations/packages', [
            'organization' => OrganizationData::fromModel($organization),
            'packages' => $packages,
            'filters' => $packageFiltersData,
            'facets' => fn () => $this->buildPackageFacetsAction->handle($organization, $request->user()),
            'canUploadPackages' => request()->user()?->can('managePackages', $organization) ?? false,
            'maxUploadSize' => config('pricore.uploads.max_size'),
        ]);
    }

    public function destroy(Request $request, Organization $organization, Package $package, DispatchSecurityEventAction $dispatchSecurityEventAction): RedirectResponse
    {
        if ($package->organization_uuid !== $organization->uuid || ! $this->packageAccessResolver->canAccess($request->user(), $package)) {
            abort(404);
        }

        $this->authorize('deleteRepository', $organization);

        $this->recordActivityTask->handle(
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

        return redirect()
            ->route('organizations.packages.index', $organization)
            ->with('status', 'Package deleted successfully.');
    }

    public function show(Request $request, Organization $organization, Package $package, ListPackageUsagesAction $listPackageUsagesAction): Response
    {
        $this->authorize('view', $organization);

        abort_unless($this->packageAccessResolver->canAccess($request->user(), $package), 404);

        if ($request->user() && ! $request->hasHeader('X-Inertia-Partial-Data') && ! $request->hasAny(['query', 'type', 'page', 'version'])) {
            $this->recordPackageView->handle($request->user(), $package);
        }

        $package->setRelation('organization', $organization);

        $query = $request->query('query', '');
        $type = $request->query('type', '');

        $versions = function () use ($package, $query, $type) {
            $versionsQuery = $package->versions()
                ->with(['advisoryMatches' => fn (HasMany $matches) => $matches->withDismissed()->with('advisory')])
                ->when($query, fn ($q) => $q->where(function ($q) use ($query) {
                    $q->whereLike('version', "%{$query}%")
                        ->orWhereLike('source_reference', "%{$query}%");
                }))
                ->when($type === 'stable', fn ($q) => $q->stable())
                ->when($type === 'dev', fn ($q) => $q->dev())
                ->orderBySemanticVersion('desc');

            return $versionsQuery
                ->paginate(15)
                ->withQueryString()
                ->through(fn ($version) => PackageVersionData::fromModel(
                    $version,
                    $package->repository?->provider,
                    $package->repository?->repo_identifier
                ));
        };

        $activeVersion = function () use ($request, $package) {
            $versionUuid = $request->query('version');
            if (! is_string($versionUuid) || ! Str::isUuid($versionUuid)) {
                return null;
            }

            $version = $package->versions()->with(['advisoryMatches' => fn (HasMany $matches) => $matches->withDismissed()->with('advisory')])->find($versionUuid);

            return $version ? $this->versionDetail($package, $version) : null;
        };

        $primaryVersion = function () use ($package) {
            $version = $package->versions()->stable()->orderBySemanticVersion('desc')->first()
                ?? $package->versions()->orderBySemanticVersion('desc')->first();

            return $version ? $this->versionDetail($package, $version) : null;
        };

        return Inertia::render('organizations/packages/show', [
            'organization' => OrganizationData::fromModel($organization),
            'package' => fn () => PackageData::fromModel($package),
            'versions' => $versions,
            'usages' => fn () => $listPackageUsagesAction->handle($organization, $package, $request->user()),
            'filters' => [
                'query' => $query,
                'type' => $type,
            ],
            'downloadStats' => fn () => $this->downloadStats->handle($package),
            'versionDailyDownloads' => Inertia::optional(fn () => $this->versionDownloadStats->handle($package)),
            'canManageVersions' => fn () => request()->user()?->can('deleteRepository', $organization) ?? false,
            'canDeletePackage' => fn () => request()->user()?->can('deleteRepository', $organization) ?? false,
            'canUploadVersions' => fn () => $package->is_artifact && (request()->user()?->can('managePackages', $organization) ?? false),
            'maxUploadSize' => config('pricore.uploads.max_size'),
            'activeVersion' => $activeVersion,
            'primaryVersion' => $primaryVersion,
        ]);
    }

    private function versionDetail(Package $package, PackageVersion $version): PackageVersionDetailData
    {
        return PackageVersionDetailData::fromModel(
            $version,
            $package->repository?->provider,
            $package->repository?->repo_identifier,
            $package->repository?->custom_base_url,
        );
    }
}
