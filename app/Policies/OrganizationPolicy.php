<?php

namespace App\Policies;

use App\Models\Organization;
use App\Models\Pivots\OrganizationUserPivot;
use App\Models\User;

class OrganizationPolicy
{
    public function view(User $user, Organization $organization): bool
    {
        return $organization->members()->where('user_uuid', $user->uuid)->exists();
    }

    public function viewSettings(User $user, Organization $organization, ?OrganizationUserPivot $membership = null): bool
    {
        // Only the navigation passes a membership from its fresh user query.
        // Ordinary authorization calls always look up the current role.
        if ($membership !== null && $membership->user_uuid === $user->uuid
            && $membership->organization_uuid === $organization->uuid) {
            return $membership->role->canManageSettings();
        }

        /** @var User|null $member */
        $member = $organization->members()->where('user_uuid', $user->uuid)->first();

        if (! $member) {
            return false;
        }

        $pivot = $member->pivot;

        if (! $pivot instanceof OrganizationUserPivot) {
            return false;
        }

        return $pivot->role->canManageSettings();
    }

    public function update(User $user, Organization $organization): bool
    {
        return $this->viewSettings($user, $organization);
    }

    public function manageMembers(User $user, Organization $organization, ?OrganizationUserPivot $membership = null): bool
    {
        return $this->viewSettings($user, $organization, $membership);
    }

    public function delete(User $user, Organization $organization): bool
    {
        return $organization->owner_uuid === $user->uuid;
    }

    public function updateSlug(User $user, Organization $organization): bool
    {
        return $organization->owner_uuid === $user->uuid;
    }

    public function managePackages(User $user, Organization $organization): bool
    {
        return $this->viewSettings($user, $organization);
    }

    public function deleteRepository(User $user, Organization $organization, ?OrganizationUserPivot $membership = null): bool
    {
        return $this->viewSettings($user, $organization, $membership);
    }
}
