<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Organization\Actions\CreateOrganizationAction;
use App\Domains\Organization\Contracts\Data\OrganizationData;
use App\Domains\Organization\Requests\StoreOrganizationRequest;
use App\Domains\Organization\Requests\UpdateOrganizationRequest;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Spatie\LaravelData\PaginatedDataCollection;

class OrganizationController extends ApiController
{
    /**
     * List organizations accessible to the authenticated token.
     *
     * @return PaginatedDataCollection<array-key, OrganizationData>
     */
    public function index(Request $request): PaginatedDataCollection
    {
        $accessToken = $this->accessToken($request);

        if ($accessToken->organization_uuid !== null) {
            // An organization-scoped token can only ever see its own organization.
            $query = Organization::query()->whereKey($accessToken->organization_uuid);
        } else {
            /** @var User $user */
            $user = $request->user();
            // Keep the relation: its getQuery() selects the joined pivot uuid over the organization's.
            $query = $user->organizations();
        }

        $organizations = $query
            ->orderBy('name')
            ->paginate($this->perPage($request))
            ->through(fn ($organization) => OrganizationData::fromModel($organization));

        return OrganizationData::collect($organizations, PaginatedDataCollection::class);
    }

    /**
     * Create an organization.
     *
     * You become its owner. Requires a personal access token.
     */
    public function store(StoreOrganizationRequest $request, CreateOrganizationAction $createOrganization): OrganizationData
    {
        $this->requirePersonalAccessToken($request);

        /** @var User $user */
        $user = $request->user();

        return $createOrganization->handle(
            name: $request->validated('name'),
            ownerUuid: $user->uuid,
        );
    }

    /**
     * Get an organization.
     */
    public function show(Request $request, Organization $organization): OrganizationData
    {
        $this->authorize('view', $organization);

        return OrganizationData::fromModel($organization);
    }

    /**
     * Update an organization.
     *
     * Only the owner can change the slug, with a personal access token.
     */
    public function update(UpdateOrganizationRequest $request, Organization $organization): OrganizationData
    {
        // Only the owner may change the slug, so an organization token (which
        // acts as the owner) must not: an admin could otherwise create one.
        $user = $request->user();
        $isOwner = $user !== null
            && $organization->owner_uuid === $user->uuid
            && $this->accessToken($request)->organization_uuid === null;

        $attributes = ['name' => $request->validated('name')];

        if ($isOwner && $request->has('slug')) {
            $attributes['slug'] = $request->validated('slug');
        }

        $organization->update($attributes);

        return OrganizationData::fromModel($organization->refresh());
    }

    /**
     * Delete an organization with everything in it.
     *
     * Only the owner can do this, with a personal access token.
     */
    public function destroy(Request $request, Organization $organization): Response
    {
        // Deleting is reserved for the owner, which an organization token only stands in for.
        $this->requirePersonalAccessToken($request);
        $this->authorize('delete', $organization);

        $organization->delete();

        return response()->noContent();
    }
}
