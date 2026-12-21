<?php

namespace App\Domains\Mirror\Http\Controllers;

use App\Domains\Activity\Actions\RecordActivityTask;
use App\Domains\Activity\Contracts\Enums\ActivityType;
use App\Domains\Mirror\Actions\DeleteMirrorAction;
use App\Domains\Mirror\Contracts\Data\MirrorData;
use App\Domains\Mirror\Contracts\Data\MirrorSyncLogData;
use App\Domains\Mirror\Contracts\Enums\MirrorSyncMode;
use App\Domains\Mirror\Http\Requests\StoreMirrorRequest;
use App\Domains\Mirror\Jobs\SyncMirrorJob;
use App\Domains\Organization\Contracts\Data\OrganizationData;
use App\Domains\Package\Actions\BuildVisiblePackagesConstraintAction;
use App\Domains\Package\Actions\HasHiddenPackagesAction;
use App\Domains\Package\Contracts\Data\PackageData;
use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Domains\Repository\Contracts\Enums\RepositorySyncStatus;
use App\Models\Mirror;
use App\Models\Organization;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class MirrorController
{
    use AuthorizesRequests;

    /**
     * The mirror page previews its most recently updated packages and links
     * to the filtered package list for the rest.
     */
    public const int PACKAGE_PREVIEW_LIMIT = 10;

    public function __construct(
        protected RecordActivityTask $recordActivityTask,
        protected DeleteMirrorAction $deleteMirrorAction,
        protected PackageAccessResolverInterface $packageAccessResolver,
        protected BuildVisiblePackagesConstraintAction $buildVisiblePackagesConstraintAction,
    ) {}

    public function index(Request $request, Organization $organization): Response
    {
        $this->authorize('viewSettings', $organization);

        $mirrors = $organization->mirrors()
            ->withCount(['packages' => $this->buildVisiblePackagesConstraintAction->handle($request->user(), $organization)])
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn (Mirror $mirror) => MirrorData::fromModel($mirror));

        return Inertia::render('organizations/settings/mirrors', [
            'organization' => OrganizationData::fromModel($organization),
            'mirrors' => $mirrors,
            'onDemandMirrorsEnabled' => MirrorSyncMode::onDemandEnabled(),
        ]);
    }

    public function show(Request $request, Organization $organization, Mirror $mirror): Response
    {
        if ($mirror->organization_uuid !== $organization->uuid) {
            abort(404);
        }

        $this->authorize('viewSettings', $organization);

        $mirror->loadCount(['packages' => $this->buildVisiblePackagesConstraintAction->handle($request->user(), $organization)]);

        $packages = $this->packageAccessResolver->visiblePackagesQuery($request->user(), $organization)
            ->where('packages.mirror_uuid', $mirror->uuid)
            ->with(['repository', 'mirror'])
            ->withCount('versions')
            ->withLatestStableVersion()
            ->latest('updated_at')
            ->limit(static::PACKAGE_PREVIEW_LIMIT)
            ->get()
            ->map(fn ($package) => PackageData::fromModel($package));

        $syncLogs = $mirror->syncLogs()
            ->orderBy('started_at', 'desc')
            ->limit(10)
            ->get()
            ->map(fn ($mirrorSyncLog) => MirrorSyncLogData::fromModel($mirrorSyncLog));

        return Inertia::render('organizations/settings/mirrors/show', [
            'organization' => OrganizationData::fromModel($organization),
            'mirror' => MirrorData::fromModel($mirror),
            'packages' => $packages,
            'syncLogs' => $syncLogs,
        ]);
    }

    public function store(StoreMirrorRequest $request, Organization $organization): RedirectResponse
    {
        $this->authorize('viewSettings', $organization);

        $mirror = $organization->mirrors()->create([
            'name' => $request->validated('name'),
            'url' => $request->validated('url'),
            'sync_mode' => $request->validated('sync_mode', MirrorSyncMode::Full->value),
            'auth_type' => $request->validated('auth_type'),
            'auth_credentials' => $request->authCredentials(),
            'mirror_dist' => $request->validated('mirror_dist', true),
            'lazy_dist' => $request->validated('lazy_dist', false),
            'sync_status' => RepositorySyncStatus::Pending,
        ]);

        $this->recordActivityTask->handle(
            organization: $organization,
            type: ActivityType::MirrorAdded,
            subject: $mirror,
            actor: $request->user(),
            properties: ['name' => $mirror->name],
        );

        SyncMirrorJob::dispatch($mirror);

        return redirect()
            ->route('organizations.settings.mirrors.index', $organization)
            ->with('status', 'Registry mirror added. Sync has started.');
    }

    public function destroy(Request $request, Organization $organization, Mirror $mirror, HasHiddenPackagesAction $hasHiddenPackagesAction): RedirectResponse
    {
        if ($mirror->organization_uuid !== $organization->uuid) {
            abort(404);
        }

        $this->authorize('viewSettings', $organization);

        $deletePackages = $request->boolean('delete_packages');

        if ($deletePackages) {
            $this->authorize('deleteRepository', $organization);

            if ($hasHiddenPackagesAction->handle($request->user(), $organization, $mirror->packages())) {
                return back()->with('error', "This mirror has packages you can't access, so they can't be deleted. Remove the mirror and keep its packages instead.");
            }
        }

        $this->recordActivityTask->handle(
            organization: $organization,
            type: ActivityType::MirrorRemoved,
            subject: $mirror,
            actor: $request->user(),
            properties: ['name' => $mirror->name],
        );

        $this->deleteMirrorAction->handle($mirror, $deletePackages);

        return redirect()
            ->route('organizations.settings.mirrors.index', $organization)
            ->with('status', $deletePackages
                ? 'Registry mirror and its packages removed.'
                : 'Registry mirror removed.');
    }
}
