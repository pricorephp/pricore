<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Activity\Actions\RecordActivityTask;
use App\Domains\Activity\Contracts\Enums\ActivityType;
use App\Domains\Mirror\Actions\DeleteMirrorAction;
use App\Domains\Mirror\Contracts\Data\MirrorData;
use App\Domains\Mirror\Contracts\Enums\MirrorSyncMode;
use App\Domains\Mirror\Http\Requests\StoreMirrorRequest;
use App\Domains\Mirror\Jobs\SyncMirrorJob;
use App\Domains\Package\Actions\BuildVisiblePackagesConstraintAction;
use App\Domains\Package\Actions\HasHiddenPackagesAction;
use App\Domains\Repository\Contracts\Enums\RepositorySyncStatus;
use App\Domains\Token\Contracts\Enums\TokenScope;
use App\Models\Mirror;
use App\Models\Organization;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Spatie\LaravelData\PaginatedDataCollection;

class MirrorController extends ApiController
{
    public function __construct(
        protected RecordActivityTask $recordActivity,
        protected DeleteMirrorAction $deleteMirrorAction,
        protected BuildVisiblePackagesConstraintAction $buildVisiblePackagesConstraintAction,
    ) {}

    /**
     * List registry mirrors.
     *
     * @return PaginatedDataCollection<array-key, MirrorData>
     */
    public function index(Request $request, Organization $organization): PaginatedDataCollection
    {
        $this->authorize('viewSettings', $organization);

        $mirrors = $organization->mirrors()
            ->withCount($this->visiblePackagesCount($request, $organization))
            ->orderBy('name')
            ->paginate($this->perPage($request))
            ->through(fn ($mirror) => MirrorData::fromModel($mirror));

        return MirrorData::collect($mirrors, PaginatedDataCollection::class);
    }

    /**
     * Add a registry mirror and start its first sync.
     */
    public function store(StoreMirrorRequest $request, Organization $organization): MirrorData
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

        $this->recordActivity->handle(
            organization: $organization,
            type: ActivityType::MirrorAdded,
            subject: $mirror,
            actor: $request->user(),
            properties: ['name' => $mirror->name],
        );

        SyncMirrorJob::dispatch($mirror);

        return MirrorData::fromModel($mirror->loadCount($this->visiblePackagesCount($request, $organization)));
    }

    /**
     * Get a registry mirror.
     */
    public function show(Request $request, Organization $organization, Mirror $mirror): MirrorData
    {
        $this->authorize('viewSettings', $organization);
        $this->ensureBelongsToOrganization($organization, $mirror);

        return MirrorData::fromModel($mirror->loadCount($this->visiblePackagesCount($request, $organization)));
    }

    /**
     * Start a mirror sync.
     */
    public function sync(Request $request, Organization $organization, Mirror $mirror): MirrorData
    {
        $this->authorize('viewSettings', $organization);
        $this->ensureBelongsToOrganization($organization, $mirror);

        $mirror->update(['sync_status' => RepositorySyncStatus::Pending]);

        SyncMirrorJob::dispatch($mirror);

        return MirrorData::fromModel($mirror->loadCount($this->visiblePackagesCount($request, $organization)));
    }

    /**
     * Delete a registry mirror.
     *
     * Its packages are kept unless `delete_packages` is set, which also requires
     * the `delete:packages` scope.
     */
    public function destroy(Request $request, Organization $organization, Mirror $mirror, HasHiddenPackagesAction $hasHiddenPackagesAction): Response
    {
        $this->authorize('viewSettings', $organization);
        $this->ensureBelongsToOrganization($organization, $mirror);

        // Query strings carry "true" and "false", which the boolean rule refuses.
        if ($request->has('delete_packages')) {
            $request->merge(['delete_packages' => $request->boolean('delete_packages')]);
        }

        $request->validate(['delete_packages' => ['sometimes', 'boolean']]);

        $deletePackages = $request->boolean('delete_packages');

        if ($deletePackages) {
            abort_unless(
                $this->accessToken($request)->hasScopeIn($organization, TokenScope::DeletePackages),
                403,
                "Deleting a mirror's packages requires the 'delete:packages' scope.",
            );

            $this->authorize('deleteRepository', $organization);

            abort_if(
                $hasHiddenPackagesAction->handle($this->accessToken($request), $organization, $mirror->packages()),
                403,
                "This mirror has packages you can't access, so they can't be deleted. Remove the mirror and keep its packages instead.",
            );
        }

        $this->recordActivity->handle(
            organization: $organization,
            type: ActivityType::MirrorRemoved,
            subject: $mirror,
            actor: $request->user(),
            properties: ['name' => $mirror->name],
        );

        $this->deleteMirrorAction->handle($mirror, $deletePackages);

        return response()->noContent();
    }

    private function ensureBelongsToOrganization(Organization $organization, Mirror $mirror): void
    {
        abort_unless($mirror->organization_uuid === $organization->uuid, 404);
    }

    /**
     * Counts only the packages the request's token may see.
     *
     * @return array{packages: Closure}
     */
    private function visiblePackagesCount(Request $request, Organization $organization): array
    {
        return ['packages' => $this->buildVisiblePackagesConstraintAction->handle($this->accessToken($request), $organization)];
    }
}
